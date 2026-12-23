<?php

namespace App\Modules\WorkOrders\Actions;

use App\Modules\Audit\Actions\RecordAuditEvent;
use App\Modules\Identity\Models\User;
use App\Modules\WorkOrders\Models\WorkOrder;
use App\Modules\WorkOrders\Queries\WorkOrderLookup;
use App\Modules\WorkOrders\Support\ActionFields;
use App\Modules\WorkOrders\Support\OrderLocks;
use App\Modules\WorkOrders\Support\StateGuard;
use App\Support\Http\Instant;
use App\Support\Http\ProblemException;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * E02: moves the appointment of an order that is already `scheduled`, without changing its status (US-WO-13, BR-WO-E02, BR-WO-23). The reason is
 * required, the new date may be at most five minutes in the past, and nothing is checked against the other orders of the technician (by design:
 * conflicts are a future version). `reschedule_count` grows by one and the event keeps the date before and after. From `waiting` the way is T15
 * (`reschedule_visit`), which changes the status.
 */
final class RescheduleWorkOrder
{
    public function __construct(
        private readonly OrderLocks $locks,
        private readonly StateGuard $guard,
        private readonly RecordAuditEvent $audit,
        private readonly WorkOrderLookup $lookup,
    ) {}

    /**
     * @param  array<string, mixed>  $body  `expected_status`, `scheduled_at`, `reason`, optionally `estimated_duration_minutes`
     *
     * @throws ProblemException 404, 409
     * @throws ValidationException 422
     */
    public function handle(User $actor, string $workOrderId, array $body): WorkOrder
    {
        DB::transaction(function () use ($actor, $workOrderId, $body): void {
            $order = $this->locks->lock($workOrderId, $actor);
            $this->guard->inStatus($order, $actor, 'reschedule', ['scheduled'], (string) ($body['expected_status'] ?? ''));

            $now = CarbonImmutable::now();
            $fields = new ActionFields($body);
            $at = $fields->appointment('scheduled_at', $now);
            $reason = $fields->text('reason');
            $fields->done();

            $iso = fn (?\DateTimeInterface $instant): ?string => $instant === null ? null : Instant::format($instant);
            $changes = ['scheduled_at' => ['old' => $iso($order->scheduled_at), 'new' => $iso($at)]];
            $values = ['scheduled_at' => $at, 'reschedule_count' => $order->reschedule_count + 1];
            if (isset($body['estimated_duration_minutes']) && (int) $body['estimated_duration_minutes'] !== $order->estimated_duration_minutes) {
                $values['estimated_duration_minutes'] = (int) $body['estimated_duration_minutes'];
                $changes['estimated_duration_minutes'] = ['old' => $order->estimated_duration_minutes, 'new' => $values['estimated_duration_minutes']];
            }

            $order->forceFill($values)->save();
            $this->audit->handle('work_order.rescheduled', (string) $order->getKey(), $changes, reason: $reason, occurredAt: $now);
        });

        return $this->lookup->find($workOrderId, $actor);
    }
}
