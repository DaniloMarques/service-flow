<?php

namespace App\Modules\WorkOrders\Actions;

use App\Modules\Audit\Actions\RecordAuditEvent;
use App\Modules\Identity\Models\User;
use App\Modules\WorkOrders\Models\WorkOrder;
use App\Modules\WorkOrders\Models\WorkOrderAssignment;
use App\Modules\WorkOrders\Queries\WorkOrderLookup;
use App\Modules\WorkOrders\Support\ActionFields;
use App\Modules\WorkOrders\Support\AssignableTechnicians;
use App\Modules\WorkOrders\Support\OrderLocks;
use App\Modules\WorkOrders\Support\StateGuard;
use App\Support\Http\ProblemException;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * E01: gives an order to another technician without changing its status or its appointment (US-WO-10, BR-WO-22, BR-WO-21, BR-WO-E01). Allowed in
 * `assigned`, `scheduled` and `waiting` (not in `in_progress`: pause first). The assignment of the old technician is closed with the reason and
 * the new one is opened, and `technician_id` follows in the same transaction, so the old technician loses the order at once (BR-PER-04).
 * Locks: customer, order, then the link and the profile of the NEW technician (the global lock order); the old one needs none, since taking an order
 * from a technician does not change what his deactivation would find that it did not already count.
 */
final class ReassignWorkOrder
{
    public function __construct(
        private readonly OrderLocks $locks,
        private readonly StateGuard $guard,
        private readonly AssignableTechnicians $technicians,
        private readonly RecordAuditEvent $audit,
        private readonly WorkOrderLookup $lookup,
    ) {}

    /**
     * @param  array<string, mixed>  $body  `expected_status`, `technician_id`, `reason`
     *
     * @throws ProblemException 404, 409 `work_order_locked`, `invalid_status_transition` or `action_not_allowed_in_status`
     * @throws ValidationException 422
     */
    public function handle(User $actor, string $workOrderId, array $body): WorkOrder
    {
        DB::transaction(function () use ($actor, $workOrderId, $body): void {
            $order = $this->locks->lock($workOrderId, $actor);
            $this->guard->inStatus($order, $actor, 'reassign', ['assigned', 'scheduled', 'waiting'], (string) ($body['expected_status'] ?? ''));

            $fields = new ActionFields($body);
            $technicianId = $fields->text('technician_id');
            $reason = $fields->text('reason');
            if ($technicianId !== null && $technicianId === $order->technician_id) {
                $fields->fail('technician_id', 'invalid_choice');
            }
            $fields->done();

            $technician = $this->technicians->lock((string) $technicianId);
            $now = CarbonImmutable::now();
            $previous = $order->technician_id;

            WorkOrderAssignment::query()->where('work_order_id', $order->getKey())->whereNull('unassigned_at')
                ->update(['unassigned_at' => $now->format('Y-m-d H:i:s.uP'), 'unassigned_by' => (string) $actor->getKey(), 'end_reason' => $reason]);
            WorkOrderAssignment::query()->create(['work_order_id' => $order->getKey(), 'technician_id' => $technician->getKey(), 'assigned_at' => $now, 'assigned_by' => (string) $actor->getKey()]);
            $order->forceFill(['technician_id' => $technician->getKey()])->save();

            $this->audit->handle('work_order.reassigned', (string) $order->getKey(), ['technician_id' => ['old' => $previous, 'new' => (string) $technician->getKey()]], reason: $reason, occurredAt: $now);
        });

        return $this->lookup->find($workOrderId, $actor);
    }
}
