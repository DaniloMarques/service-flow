<?php

use App\Modules\Tenancy\Actions\NextCounterValue;
use App\Modules\Tenancy\TenantContext;
use App\Support\Http\ProblemException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Cleanup;
use Tests\Support\ParallelWorkers;
use Tests\Support\StandInWorkOrders;
use Tests\Support\Tenant;
use Tests\Support\Tenants;
use Tests\Support\TestTables;

// Concurrency: real connections, real processes, no per-test transaction. The idempotency is the production
// RunIdempotently over the real idempotency_keys table; only the work order row is a stand-in (tests_work_orders) for now.

beforeEach(function (): void {
    Cleanup::all();
    TestTables::create();
    $this->a = Tenants::create('Empresa A');
    $this->b = Tenants::create('Empresa B');
});

afterEach(fn () => Cleanup::all());

/** @return array<string, mixed> */
function g06Creation(Tenant $tenant, ?string $key = null, string $payload = 'p', array $options = []): array
{
    return [
        'company' => $tenant->id(),
        'user' => $tenant->owner->getKey(),
        'key' => $key,
        'payload' => $payload,
        'options' => $options,
    ];
}

function g06Counter(Tenant $tenant): int
{
    return (int) app(TenantContext::class)->run($tenant->id(), fn () => DB::selectOne("select last_value from company_counters where name = 'work_order'")->last_value);
}

function g06Rows(string $sql, array $bindings = []): array
{
    // sf_maintenance bypasses RLS: counts what is really committed, whatever the tenant.
    return DB::connection('maintenance')->select($sql, $bindings);
}

test('ISO-76: 100 parallel creations from 25 real processes give 1 to 50 per company, no gaps', function (): void {
    $processes = array_fill(0, 25, [g06Creation($this->a, options: ['hold_ms' => 15]), g06Creation($this->b, options: ['hold_ms' => 15]), g06Creation($this->a, options: ['hold_ms' => 15]), g06Creation($this->b, options: ['hold_ms' => 15])]);

    $started = microtime(true);
    $results = ParallelWorkers::run($processes);
    $elapsed = microtime(true) - $started;

    expect($results)->toHaveCount(100)
        ->and(array_filter($results, fn (array $r): bool => ! $r['ok']))->toBeEmpty();

    foreach ([$this->a, $this->b] as $tenant) {
        $seqs = array_column(array_filter($results, fn (array $r): bool => $r['company'] === $tenant->id()), 'body');
        $seqs = array_column($seqs, 'number_seq');
        sort($seqs);

        expect($seqs)->toBe(range(1, 50));
    }

    $rows = g06Rows('select company_id, count(*) c, min(number_seq) mn, max(number_seq) mx, count(distinct number) dn from tests_work_orders group by company_id');
    expect($rows)->toHaveCount(2);
    foreach ($rows as $row) {
        expect([(int) $row->c, (int) $row->mn, (int) $row->mx, (int) $row->dn])->toBe([50, 1, 50, 50]);
    }

    expect([g06Counter($this->a), g06Counter($this->b)])->toBe([50, 50]);

    $backends = array_unique(array_column($results, 'backend_pid'));
    $waited = array_filter(array_column($results, 'wait_ms'), fn (int $ms): bool => $ms >= 10);

    // Evidence for (the log folder is not versioned).
    file_put_contents(storage_path('logs/race-iso76.txt'), json_encode([
        'creations' => count($results),
        'processes' => 25,
        'distinct_backend_pids' => count($backends),
        'creations_that_waited_on_the_counter_lock_ms_ge_10' => count($waited),
        'max_counter_wait_ms' => max(array_column($results, 'wait_ms')),
        'elapsed_s' => round($elapsed, 2),
    ], JSON_PRETTY_PRINT));

    expect(count($backends))->toBeGreaterThanOrEqual(20)
        ->and(count($waited))->toBeGreaterThan(0);
})->group('concurrency');

test('control: the rejected MAX()+1 numbering does break under the same parallel load', function (): void {
    $task = g06Creation($this->a, options: ['hold_ms' => 50, 'naive_counter' => true]);
    $results = ParallelWorkers::run(array_fill(0, 25, [$task]));

    $failures = array_filter($results, fn (array $r): bool => ! $r['ok']);

    // Every process reads the same maximum before any commit: the UNIQUE constraint rejects the losers.
    expect($failures)->not->toBeEmpty()
        ->and(implode(' ', array_column($failures, 'error')))->toContain('Unique violation');
})->group('concurrency');

test('the same Idempotency-Key sent at once by 10 processes creates one order and 9 replays', function (): void {
    $task = g06Creation($this->a, key: 'key-concurrent-1', payload: 'same body', options: ['hold_ms' => 300]);
    $results = ParallelWorkers::run(array_fill(0, 10, [$task]));

    expect(array_filter($results, fn (array $r): bool => ! $r['ok']))->toBeEmpty();

    $created = array_filter($results, fn (array $r): bool => ! $r['replayed']);
    $replayed = array_filter($results, fn (array $r): bool => $r['replayed']);

    expect($created)->toHaveCount(1)
        ->and($replayed)->toHaveCount(9);

    $original = array_values($created)[0]['body'];
    foreach ($replayed as $replay) {
        expect($replay['status'])->toBe(201)->and($replay['body'])->toBe($original);
    }

    expect((int) g06Rows('select count(*) c from tests_work_orders')[0]->c)->toBe(1)
        ->and(g06Counter($this->a))->toBe(1)
        ->and((int) g06Rows('select count(*) c from idempotency_keys')[0]->c)->toBe(1);
})->group('concurrency');

test('same key and same payload replays the original order; same key with another payload is rejected (ISO-78)', function (): void {
    $first = StandInWorkOrders::create($this->a->id(), $this->a->owner->getKey(), 'k1', 'payload one');
    $again = StandInWorkOrders::create($this->a->id(), $this->a->owner->getKey(), 'k1', 'payload one');

    expect($first['replayed'])->toBeFalse()
        ->and($again['replayed'])->toBeTrue()
        ->and($again['body'])->toBe($first['body']);

    expect(fn () => StandInWorkOrders::create($this->a->id(), $this->a->owner->getKey(), 'k1', 'payload two'))
        ->toThrow(fn (ProblemException $e) => expect($e->problemCode)->toBe('idempotency_key_reuse'));

    expect((int) g06Rows('select count(*) c from tests_work_orders')[0]->c)->toBe(1);
})->group('concurrency');

test('ISO-77: the same key used in two companies, or by two users of one company, makes distinct orders', function (): void {
    $colleague = $this->a->addMember('dispatcher');

    $inA = StandInWorkOrders::create($this->a->id(), $this->a->owner->getKey(), 'shared-key', 'p');
    $inB = StandInWorkOrders::create($this->b->id(), $this->b->owner->getKey(), 'shared-key', 'p');
    $byColleague = StandInWorkOrders::create($this->a->id(), $colleague->getKey(), 'shared-key', 'p');

    expect([$inA['replayed'], $inB['replayed'], $byColleague['replayed']])->toBe([false, false, false])
        ->and(array_unique([$inA['body']['id'], $inB['body']['id'], $byColleague['body']['id']]))->toHaveCount(3)
        ->and([$inA['body']['number_seq'], $inB['body']['number_seq'], $byColleague['body']['number_seq']])->toBe([1, 1, 2]);
})->group('concurrency');

test('a failure after the key was inserted rolls back key, order and counter; the retry recreates without a gap', function (): void {
    expect(fn () => StandInWorkOrders::create($this->a->id(), $this->a->owner->getKey(), 'k-fail', 'p', ['fail_after_key' => true]))
        ->toThrow(RuntimeException::class);

    expect((int) g06Rows('select count(*) c from idempotency_keys')[0]->c)->toBe(0)
        ->and((int) g06Rows('select count(*) c from tests_work_orders')[0]->c)->toBe(0)
        ->and(g06Counter($this->a))->toBe(0);

    $retry = StandInWorkOrders::create($this->a->id(), $this->a->owner->getKey(), 'k-fail', 'p');

    expect($retry['replayed'])->toBeFalse()
        ->and($retry['body']['number_seq'])->toBe(1);
})->group('concurrency');

test('an expired key that was not deleted is replaced, not replayed and not a conflict', function (): void {
    $old = StandInWorkOrders::create($this->a->id(), $this->a->owner->getKey(), 'k-old', 'payload one');
    // The key outlives its 24 hours without the hourly job having removed it yet.
    app(TenantContext::class)->run($this->a->id(), fn () => DB::update("update idempotency_keys set expires_at = now() - interval '1 minute' where key = 'k-old'"));

    expect((int) g06Rows('select count(*) c from idempotency_keys where expires_at <= now()')[0]->c)->toBe(1);

    // Same payload: still a new order. Different payload: no 422 either, the old key counts as absent.
    $same = StandInWorkOrders::create($this->a->id(), $this->a->owner->getKey(), 'k-old', 'payload one');
    expect($same['replayed'])->toBeFalse()
        ->and($same['body']['id'])->not->toBe($old['body']['id'])
        ->and($same['body']['number_seq'])->toBe(2);

    $row = g06Rows('select resource_id, expires_at > now() as valid from idempotency_keys where key = ?', ['k-old']);
    expect($row)->toHaveCount(1)
        ->and($row[0]->resource_id)->toBe($same['body']['id'])
        ->and($row[0]->valid)->toBeTrue();
})->group('concurrency');

test('number_seq 100000, 999999, 1000000 and 1000001 give distinct numbers without violating UNIQUE', function (): void {
    $numbers = [];

    foreach ([99999 => 100000, 999998 => 999999, 999999 => 1000000, 1000000 => 1000001] as $from => $expected) {
        app(TenantContext::class)->run($this->a->id(), fn () => DB::update("update company_counters set last_value = ? where name = 'work_order'", [$from]));

        $result = StandInWorkOrders::create($this->a->id(), $this->a->owner->getKey());
        expect($result['body']['number_seq'])->toBe($expected);
        $numbers[$expected] = $result['body']['number'];
    }

    expect($numbers)->toBe([
        100000 => 'OS-2026-100000',
        999999 => 'OS-2026-999999',
        1000000 => 'OS-2026-1000000',
        1000001 => 'OS-2026-1000001',
    ]);

    // Why the CASE matters: lpad alone truncates and would collide with number_seq 100000.
    expect(DB::selectOne("select lpad('1000000', 6, '0') as n")->n)->toBe('100000');
    // Why sorting by the string is wrong: the text order puts 1000000 before 999999.
    expect($numbers[1000000] < $numbers[999999])->toBeTrue();
})->group('concurrency');

test('the counter is given back on rollback (no gap) and companies count independently', function (): void {
    $tenant = app(TenantContext::class);

    $thrown = false;
    try {
        $tenant->run($this->a->id(), fn () => DB::transaction(function (): void {
            app(NextCounterValue::class)();
            throw new RuntimeException('creation failed after the counter');
        }));
    } catch (RuntimeException) {
        $thrown = true;
    }

    expect($thrown)->toBeTrue()
        ->and($tenant->run($this->a->id(), fn () => app(NextCounterValue::class)()))->toBe(1)
        ->and($tenant->run($this->b->id(), fn () => app(NextCounterValue::class)()))->toBe(1)
        ->and($tenant->run($this->a->id(), fn () => app(NextCounterValue::class)()))->toBe(2);
})->group('concurrency');

test('the counter creates its row on first use when the seed is missing (ON CONFLICT covers absence)', function (): void {
    $tenant = app(TenantContext::class);
    // sf_app cannot delete counters: the owner removes the seed (TRUNCATE is not subject to RLS).
    DB::connection('pgsql_owner')->unprepared('TRUNCATE company_counters');

    expect($tenant->run($this->a->id(), fn () => app(NextCounterValue::class)()))->toBe(1);
})->group('concurrency');

test('the process starts clean: no tenant survives in the database session', function (): void {
    expect(Str::length((string) DB::selectOne("select current_setting('app.company_id', true) as c")->c))->toBe(0);
})->group('concurrency');
