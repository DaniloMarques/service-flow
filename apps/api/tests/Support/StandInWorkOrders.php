<?php

namespace Tests\Support;

use App\Modules\Tenancy\Actions\NextCounterValue;
use App\Modules\Tenancy\Idempotency\IdempotentResponse;
use App\Modules\Tenancy\Idempotency\RequestFingerprint;
use App\Modules\Tenancy\Idempotency\RunIdempotently;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * The only part of the creation flow that is still a stand-in: the work order itself is a row of tests_work_orders until
 * the real table exists. The idempotency (key, replay, expiry, rollback) is the production RunIdempotently, and the
 * numbering is the production NextCounterValue, so the concurrency tests exercise the code that ships.
 */
final class StandInWorkOrders
{
    /**
     * @param  array{hold_ms?: int, fail_after_key?: bool, year?: int, naive_counter?: bool}  $options
     * @return array{replayed: bool, status: int, body: array<string, mixed>, wait_ms: int, backend_pid: int}
     */
    public static function create(string $companyId, string $userId, ?string $key = null, string $payload = 'payload', array $options = []): array
    {
        return app(TenantContext::class)->run($companyId, function () use ($companyId, $userId, $key, $payload, $options): array {
            $backend = (int) DB::selectOne('select pg_backend_pid() as pid')->pid;
            $waitMs = 0;

            $outcome = app(RunIdempotently::class)->handle(
                'work-orders.store',
                $key,
                RequestFingerprint::of(['payload' => $payload]),
                function () use ($companyId, $userId, $options, &$waitMs): IdempotentResponse {
                    if ($options['fail_after_key'] ?? false) {
                        throw new RuntimeException('failure after the idempotency key was inserted');
                    }

                    $before = hrtime(true);
                    // naive_counter is the rejected MAX()+1 alternative, kept only as a control that the race tests can fail.
                    $seq = ($options['naive_counter'] ?? false)
                        ? (int) DB::selectOne('select coalesce(max(number_seq), 0) + 1 as n from tests_work_orders')->n
                        : app(NextCounterValue::class)();
                    $waitMs = (int) ((hrtime(true) - $before) / 1_000_000);

                    if (($options['hold_ms'] ?? 0) > 0) {
                        DB::select('select pg_sleep(?)', [$options['hold_ms'] / 1000]);
                    }

                    $id = (string) Str::uuid7();
                    DB::insert('insert into tests_work_orders (id, company_id, number_seq, number_year, created_by) values (?, ?, ?, ?, ?)', [$id, $companyId, $seq, $options['year'] ?? 2026, $userId]);
                    $number = (string) DB::selectOne('select number from tests_work_orders where id = ?', [$id])->number;

                    return new IdempotentResponse(201, ['id' => $id, 'number' => $number, 'number_seq' => $seq], 'work_order', $id);
                },
            );

            return ['replayed' => $outcome->replayed, 'status' => $outcome->status, 'body' => $outcome->body, 'wait_ms' => $waitMs, 'backend_pid' => $backend];
        }, $userId);
    }
}
