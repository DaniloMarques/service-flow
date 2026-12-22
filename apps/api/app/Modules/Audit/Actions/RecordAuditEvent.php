<?php

namespace App\Modules\Audit\Actions;

use App\Modules\Audit\AuditCatalog;
use App\Modules\Audit\AuditChanges;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Audit\Models\AuditLogClientData;
use App\Modules\Tenancy\TenantContext;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The one writer of audit_logs (data-model.md 6 and 7.20, BR-AUD-01..04). It is called inside the transaction of the
 * fact it records, so a failure here undoes the change (BR-AUD-01), and the row is append-only in the database.
 *
 * The event must be in the catalog, sensitive fields are reduced to `{"changed": true}` and financial ones go to
 * `restricted_changes`. The actor is the user of the tenant context (a system event has none). IP and user agent of an
 * HTTP request go to audit_log_client_data, purged after 90 days; a job or command has none.
 */
final class RecordAuditEvent
{
    public function __construct(
        private readonly TenantContext $tenant,
        private readonly Request $request,
    ) {}

    /**
     * @param  string  $eventType  "<entity>.<event>" of AuditCatalog, for example "customer.archived"
     * @param  array<string, mixed>  $changes  field => {old, new}; see AuditChanges::between()
     * @param  array<string, mixed>  $restrictedChanges  financial fields only
     * @param  CarbonInterface|null  $occurredAt  the instant captured once by the transaction, so that its events and its
     *                                            status history row share it (data-model.md 6.1); now when omitted
     * @param  string|null  $actorUserId  the author of a fact that a job records on his behalf (the attachment he sent, made available by
     *                                    the verification); an HTTP request is always its own user
     */
    public function handle(string $eventType, string $entityId, array $changes = [], array $restrictedChanges = [], ?string $reason = null, ?CarbonInterface $occurredAt = null, ?string $actorUserId = null): AuditLog
    {
        $entityType = AuditCatalog::entityType($eventType);
        $userId = $actorUserId ?? $this->tenant->userId();
        $requestId = $this->request->attributes->get('request_id');

        return DB::transaction(function () use ($eventType, $entityType, $entityId, $changes, $restrictedChanges, $reason, $occurredAt, $userId, $requestId): AuditLog {
            $log = AuditLog::query()->create([
                'entity_type' => $entityType,
                'entity_id' => $entityId,
                'event_type' => $eventType,
                'actor_user_id' => $userId,
                'actor_type' => $userId === null ? 'system' : 'user',
                'occurred_at' => $occurredAt ?? now(),
                'changes' => $changes === [] ? null : AuditChanges::redact($changes),
                'restricted_changes' => $restrictedChanges === [] ? null : AuditChanges::restricted($restrictedChanges),
                'reason' => $reason,
                'request_id' => is_string($requestId) ? $requestId : null,
            ]);

            // Only an HTTP request has a client: the request id is set by AssignRequestId, which a job or command never runs.
            if (is_string($requestId)) {
                AuditLogClientData::query()->create([
                    'audit_log_id' => $log->getKey(),
                    'ip' => $this->request->ip(),
                    'user_agent' => $this->request->userAgent() === null ? null : Str::limit($this->request->userAgent(), 500, ''),
                ]);
            }

            return $log;
        });
    }
}
