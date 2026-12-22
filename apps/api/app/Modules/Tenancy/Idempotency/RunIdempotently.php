<?php

namespace App\Modules\Tenancy\Idempotency;

use App\Modules\Tenancy\TenantContext;
use App\Support\Http\ProblemException;
use Closure;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * Runs a creation once per Idempotency-Key (data-model.md 5.2), proved under real concurrency by the tests.
 *
 * Everything happens in one transaction, the same one that holds the fact: the key is committed together with the
 * resource and goes away with it on a rollback (there is no "in progress" state to clean up, and the client may retry).
 *
 *  1. An expired key that the hourly job has not removed yet counts as absent: it is deleted first.
 *  2. The key is inserted with ON CONFLICT DO NOTHING. A concurrent request with the same key waits here until the
 *     first one commits or rolls back (READ COMMITTED).
 *  3. No row inserted: a second statement reads the stored one (an INSERT that raised would abort the transaction).
 *     Same request hash returns the stored response, another hash is 422 idempotency_key_reuse.
 *  4. Inserted: the creation runs, then the response and the resource are stored on the key row.
 *
 * Without a key (optional on some routes) the creation just runs in a transaction. The scope is (company, user, route),
 * so the same key from another user or company is another key and never returns a foreign resource.
 */
final class RunIdempotently
{
    public function __construct(private readonly TenantContext $tenant) {}

    /**
     * @param  string  $route  stable name of the operation, for example "work-orders.store"
     * @param  string  $requestHash  RequestFingerprint::of() of the validated body
     * @param  Closure(): IdempotentResponse  $creation  does the work; its response is stored and replayed
     */
    public function handle(string $route, ?string $key, string $requestHash, Closure $creation): IdempotentOutcome
    {
        return DB::transaction(function () use ($route, $key, $requestHash, $creation): IdempotentOutcome {
            if ($key === null) {
                $response = $creation();

                return new IdempotentOutcome(false, $response->status, $response->body);
            }

            $companyId = $this->tenant->id();
            $userId = $this->tenant->userId() ?? throw new LogicException('An idempotent request needs an acting user.');

            DB::delete(
                'delete from idempotency_keys where company_id = ? and user_id = ? and route = ? and key = ? and expires_at <= now()',
                [$companyId, $userId, $route, $key],
            );

            $inserted = DB::selectOne(
                "insert into idempotency_keys (company_id, user_id, route, key, request_hash, expires_at)
                 values (?, ?, ?, ?, ?, now() + (? * interval '1 hour'))
                 on conflict (company_id, user_id, route, key) do nothing returning id",
                [$companyId, $userId, $route, $key, $requestHash, (int) config('serviceflow.idempotency.ttl_hours')],
            );

            if ($inserted === null) {
                return $this->replay($companyId, $userId, $route, $key, $requestHash);
            }

            $response = $creation();

            DB::update(
                'update idempotency_keys set resource_type = ?, resource_id = ?, response_status = ?, response_body = ?::jsonb
                 where company_id = ? and user_id = ? and route = ? and key = ?',
                [$response->resourceType, $response->resourceId, $response->status, json_encode($response->body, JSON_THROW_ON_ERROR), $companyId, $userId, $route, $key],
            );

            return new IdempotentOutcome(false, $response->status, $response->body);
        });
    }

    private function replay(string $companyId, string $userId, string $route, string $key, string $requestHash): IdempotentOutcome
    {
        $stored = DB::selectOne(
            'select request_hash, response_status, response_body from idempotency_keys where company_id = ? and user_id = ? and route = ? and key = ?',
            [$companyId, $userId, $route, $key],
        );

        if ($stored === null || $stored->request_hash !== $requestHash || $stored->response_status === null) {
            throw new ProblemException('idempotency_key_reuse');
        }

        return new IdempotentOutcome(true, (int) $stored->response_status, json_decode((string) $stored->response_body, true, flags: JSON_THROW_ON_ERROR));
    }
}
