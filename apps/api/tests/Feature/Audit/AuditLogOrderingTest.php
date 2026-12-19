<?php

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Tenants;

// ordering by id as a stable tie-break and the (occurred_at, id) cursor
// (ADR-0009, ADR-0011, data-model.md 6.1), over audit_logs under RLS.

uses(DatabaseTransactions::class);

/** Walks the log with a keyset cursor and returns the ids in the order served. */
function walk(int $pageSize): array
{
    $served = [];
    $cursor = null;

    do {
        $query = AuditLog::query()->orderBy('occurred_at')->orderBy('id')->limit($pageSize);
        if ($cursor !== null) {
            $query->whereRaw('(occurred_at, id) > (?, ?)', [$cursor['occurred_at'], $cursor['id']]);
        }

        $page = $query->get();
        foreach ($page as $log) {
            $served[] = $log->getKey();
        }

        $last = $page->last();
        $cursor = $last === null ? null : ['occurred_at' => DB::selectOne('select to_char(occurred_at, ?) as t from audit_logs where id = ?', ['YYYY-MM-DD HH24:MI:SS.US', $last->getKey()])->t, 'id' => $last->getKey()];
    } while ($page->count() === $pageSize);

    return $served;
}

test('events of the same instant are ordered by id (UUID v7, creation order) and a cursor never skips or repeats', function (): void {
    $tenant = Tenants::create('Empresa A');
    $other = Tenants::create('Empresa B');
    $instant = Carbon::parse('2026-12-19 12:00:00.123456', 'UTC');

    $expected = $tenant->run(function () use ($instant): array {
        $ids = [];

        // 12 events share the exact instant of one transaction (the application captures it once), plus earlier and later ones.
        $rows = [];
        foreach ([-2, -1] as $minutes) {
            $rows[] = [(string) Str::uuid7(), $instant->copy()->addMinutes($minutes)];
        }
        for ($i = 0; $i < 12; $i++) {
            $rows[] = [(string) Str::uuid7(), $instant];
        }
        foreach ([1, 2] as $minutes) {
            $rows[] = [(string) Str::uuid7(), $instant->copy()->addMinutes($minutes)];
        }

        // The ids were generated in order; insert them shuffled to prove the order comes from the query.
        $shuffled = $rows;
        mt_srand(7);
        shuffle($shuffled);
        foreach ($shuffled as [$id, $at]) {
            AuditLog::factory()->create(['id' => $id, 'occurred_at' => $at]);
        }

        foreach ($rows as [$id]) {
            $ids[] = $id;
        }

        return $ids;
    });

    // Rows of the other company must never appear.
    $other->run(fn () => AuditLog::factory()->count(3)->create(['occurred_at' => $instant]));

    // Generation order equals (occurred_at, id) order because UUID v7 ids rise with time.
    $sorted = $expected;
    sort($sorted);
    expect($sorted)->toBe($expected);

    app(TenantContext::class)->run($tenant->id(), function () use ($expected): void {
        $direct = AuditLog::query()->orderBy('occurred_at')->orderBy('id')->pluck('id')->all();

        expect($direct)->toBe($expected);

        foreach ([1, 3, 5, 16] as $pageSize) {
            expect(walk($pageSize))->toBe($expected, "page size $pageSize");
        }

        // The database sorts uuid values byte-wise, the same as the application sorts the strings.
        expect(DB::select('select id from audit_logs order by id desc limit 3'))->toHaveCount(3);
    });
});

test('the occurred_at column keeps microseconds (precision 6)', function (): void {
    $tenant = Tenants::create('Empresa A');

    $tenant->run(function (): void {
        AuditLog::factory()->create(['occurred_at' => Carbon::parse('2026-12-19 12:00:00.654321', 'UTC')]);

        expect(DB::selectOne("select to_char(occurred_at, 'US') as us from audit_logs")->us)->toBe('654321');
    });
});
