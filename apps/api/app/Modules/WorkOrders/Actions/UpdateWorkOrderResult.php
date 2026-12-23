<?php

namespace App\Modules\WorkOrders\Actions;

use App\Modules\Audit\Actions\RecordAuditEvent;
use App\Modules\Identity\Models\User;
use App\Modules\WorkOrders\Models\WorkOrder;
use App\Modules\WorkOrders\Queries\WorkOrderLookup;
use App\Modules\WorkOrders\Support\ActionFields;
use App\Modules\WorkOrders\Support\OrderLocks;
use App\Modules\WorkOrders\Support\StateGuard;
use App\Support\Http\ProblemException;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * E04: writes the result of the visit (`result_summary`, `outcome`) without changing the status (US-WO-32, US-WO-18, BR-WO-E04). Allowed in
 * `in_progress` and `waiting` (a draft: any text, `outcome` optional, null clears) and in `completed` (the result is final: summary of at least
 * 10 characters and an outcome, or the order would break the CHECK of the database). `closed` and `cancelled` are `work_order_locked` and the
 * other statuses are `action_not_allowed_in_status`. A key that is not in the body keeps what the order has; a body that changes nothing is a 200
 * without an event. The event `result_updated` keeps what changed, before and after.
 */
final class UpdateWorkOrderResult
{
    public function __construct(
        private readonly OrderLocks $locks,
        private readonly StateGuard $guard,
        private readonly RecordAuditEvent $audit,
        private readonly WorkOrderLookup $lookup,
    ) {}

    /**
     * @param  array<string, mixed>  $body  `result_summary` and/or `outcome`, optionally `expected_status`
     *
     * @throws ProblemException 404, 409
     * @throws ValidationException 422
     */
    public function handle(User $actor, string $workOrderId, array $body): WorkOrder
    {
        DB::transaction(function () use ($actor, $workOrderId, $body): void {
            $order = $this->locks->lock($workOrderId, $actor);
            $this->guard->inStatus($order, $actor, 'update_result', ['in_progress', 'waiting', 'completed'], isset($body['expected_status']) ? (string) $body['expected_status'] : null);

            $summary = array_key_exists('result_summary', $body) ? $this->summary($body['result_summary']) : $order->result_summary;
            $outcome = array_key_exists('outcome', $body) ? $body['outcome'] : $order->outcome;

            $fields = new ActionFields([]);
            if (! array_key_exists('result_summary', $body) && ! array_key_exists('outcome', $body)) {
                $fields->fail('result_summary', 'required');
            }
            if ($order->status === 'completed') {
                // The result of a finished visit is whole: the same rules as the conclusion (T12)
                if ($summary === null) {
                    $fields->fail('result_summary', 'required');
                } elseif (mb_strlen($summary) < 10) {
                    $fields->fail('result_summary', 'too_short');
                }
                if ($outcome === null) {
                    $fields->fail('outcome', 'required');
                }
            }
            $fields->done();

            $changes = [];
            foreach (['result_summary' => $summary, 'outcome' => $outcome] as $field => $new) {
                if ($order->{$field} !== $new) {
                    $changes[$field] = ['old' => $order->{$field}, 'new' => $new];
                }
            }
            if ($changes === []) {
                return;
            }

            $order->forceFill(['result_summary' => $summary, 'outcome' => $outcome])->save();
            $this->audit->handle('work_order.result_updated', (string) $order->getKey(), $changes, occurredAt: CarbonImmutable::now());
        });

        return $this->lookup->find($workOrderId, $actor);
    }

    /** A summary with only blanks is no summary. */
    private function summary(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
