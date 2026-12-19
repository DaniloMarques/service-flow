<?php

namespace Tests\Support;

use App\Modules\Tenancy\Actions\NextCounterValue;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Reference implementation of the creation flow of data-model.md 5.1 and 5.2 over the test tables:
 * expired key replaced, key inserted ON CONFLICT DO NOTHING, replay of the stored response,
 * counter as the last step, everything in one transaction. MVP builds the real action on the same SQL.
 */
final class FakeWorkOrders
{
    /**
     * @param  array{hold_ms?: int, fail_after_key?: bool, year?: int, ttl_seconds?: int, naive_counter?: bool}  $options
     * @return array{replayed: bool, status: int, body: array<string, mixed>, wait_ms: int, backend_pid: int}
     */
    public static function create(string $companyId, string $userId, ?string $key = null, string $payload = 'payload', array $options = []): array
    {
        return app(TenantContext::class)->run($companyId, fn () => DB::transaction(
            fn () => self::flow($companyId, $userId, $key, hash('sha256', $payload), $options),
        ), $userId);
    }

    /**
     * @param  array{hold_ms?: int, fail_after_key?: bool, year?: int, ttl_seconds?: int, naive_counter?: bool}  $options
     * @return array{replayed: bool, status: int, body: array<string, mixed>, wait_ms: int, backend_pid: int}
     */
    private static function flow(string $companyId, string $userId, ?string $key, string $hash, array $options): array
    {
        $backend = (int) DB::selectOne('select pg_backend_pid() as pid')->pid;
        $route = 'work-orders.store';

        if ($key !== null) {
            // An expired key that the cleanup job has not removed yet is treated as absent.
            DB::delete('delete from tests_idempotency_keys where company_id = ? and user_id = ? and route = ? and key = ? and expires_at <= now()', [$companyId, $userId, $route, $key]);

            $inserted = DB::selectOne(
                "insert into tests_idempotency_keys (company_id, user_id, route, key, request_hash, expires_at)
                 values (?, ?, ?, ?, ?, now() + (? * interval '1 second'))
                 on conflict (company_id, user_id, route, key) do nothing returning id",
                [$companyId, $userId, $route, $key, $hash, $options['ttl_seconds'] ?? 86400],
            );

            if ($inserted === null) {
                $existing = DB::selectOne('select request_hash, response_status, response_body from tests_idempotency_keys where company_id = ? and user_id = ? and route = ? and key = ?', [$companyId, $userId, $route, $key]);
                if ($existing === null || $existing->request_hash !== $hash) {
                    throw new IdempotencyKeyReuse('idempotency_key_reuse');
                }

                return ['replayed' => true, 'status' => (int) $existing->response_status, 'body' => json_decode($existing->response_body, true), 'wait_ms' => 0, 'backend_pid' => $backend];
            }

            if ($options['fail_after_key'] ?? false) {
                throw new RuntimeException('failure after the idempotency key was inserted');
            }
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

        $body = ['id' => $id, 'number' => $number, 'number_seq' => $seq];

        if ($key !== null) {
            DB::update(
                "update tests_idempotency_keys set resource_type = 'work_order', resource_id = ?, response_status = 201, response_body = ?::jsonb where company_id = ? and user_id = ? and route = ? and key = ?",
                [$id, json_encode($body), $companyId, $userId, $route, $key],
            );
        }

        return ['replayed' => false, 'status' => 201, 'body' => $body, 'wait_ms' => $waitMs, 'backend_pid' => $backend];
    }
}
