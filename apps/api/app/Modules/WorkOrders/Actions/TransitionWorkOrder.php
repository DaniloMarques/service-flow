<?php

namespace App\Modules\WorkOrders\Actions;

use App\Modules\Audit\Actions\RecordAuditEvent;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Rbac\PermissionChecker;
use App\Modules\WorkOrders\Models\WorkOrder;
use App\Modules\WorkOrders\Models\WorkOrderAssignment;
use App\Modules\WorkOrders\Models\WorkOrderStatusHistory;
use App\Modules\WorkOrders\Queries\WorkOrderLookup;
use App\Modules\WorkOrders\Support\ActionFields;
use App\Modules\WorkOrders\Support\AssignableTechnicians;
use App\Modules\WorkOrders\Support\OrderLocks;
use App\Modules\WorkOrders\Support\StateGuard;
use App\Modules\WorkOrders\Support\Workflow;
use App\Support\Http\Instant;
use App\Support\Http\ProblemException;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Every change of status of an order (T01 to T18, `POST /work-orders/{id}/transitions`, BR-WO-T00 to T18, BR-AUD-01, BR-WO-32). ONE
 * transaction, and the same steps for the twelve actions, which is what makes the matrix hold:
 *
 *  1. the customer (shared) and the order (`FOR UPDATE`), in the global order of locks (`OrderLocks`, the global lock order);
 *  2. the 409s on the locked row (`StateGuard`): locked, status that is not the one the client saw, pair outside the matrix. Two requests at the
 *     same time serialize on the lock, the second reads the new status and is a 409: exactly one wins (BR-WO-32);
 *  3. the second permission of T09, which only the status shows (`work_orders.assign` AND `schedule.manage`): 403;
 *  4. the fields of the action (`ActionFields`): 422, after the state;
 *  5. for the actions that give the order to a technician, the link and the profile locked and the four conditions read (`AssignableTechnicians`);
 *  6. the order, the assignment (`work_order_assignments` and the denormalized `technician_id` together, data-model.md 5.6), exactly ONE row of
 *     `work_order_status_history`, and the events of `audit_logs` (`assigned`, `scheduled`, ...), all with the same instant. If any write fails
 *     the transaction undoes the others: no event, no change (BR-AUD-01). The database also refuses a status that moved without its history row.
 *
 * What this class never does: change the status of a closed or cancelled order, write a pair that is not in `Workflow::TRANSITIONS`, or read the
 * status from anywhere but the locked row.
 */
final class TransitionWorkOrder
{
    public function __construct(
        private readonly OrderLocks $locks,
        private readonly StateGuard $guard,
        private readonly AssignableTechnicians $technicians,
        private readonly PermissionChecker $permissions,
        private readonly RecordAuditEvent $audit,
        private readonly WorkOrderLookup $lookup,
        private readonly Request $request,
    ) {}

    /**
     * @param  array<string, mixed>  $body  the validated body: `expected_status` and the fields of the action
     *
     * @throws ProblemException 404, 403 (second permission of T09), 409 `work_order_locked` or `invalid_status_transition`
     * @throws ValidationException 422 on the fields of the action, or a technician that cannot be assigned
     */
    public function handle(User $actor, string $workOrderId, string $action, array $body): WorkOrder
    {
        DB::transaction(function () use ($actor, $workOrderId, $action, $body): void {
            $order = $this->locks->lock($workOrderId, $actor);
            $code = $this->guard->transition($order, $actor, $action, (string) ($body['expected_status'] ?? ''));

            foreach (Workflow::permissionsOf($code) as $permission) {
                if (! $this->permissions->allows($actor, $permission)) {
                    throw new ProblemException('forbidden');
                }
            }

            $now = CarbonImmutable::now();
            $this->apply($actor, $order, $code, $action, $body, $now);
        });

        return $this->lookup->find($workOrderId, $actor);
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private function apply(User $actor, WorkOrder $order, string $code, string $action, array $body, CarbonImmutable $now): void
    {
        $fields = new ActionFields($body);
        $from = $order->status;
        $to = Workflow::TRANSITIONS[$code]['to'];
        $iso = fn (?\DateTimeInterface $at): ?string => $at === null ? null : Instant::format($at);

        $values = ['status' => $to, 'status_changed_at' => $now];
        $history = ['reason' => null, 'waiting_reason' => null, 'note' => null, 'outcome' => null];
        /** @var list<array{0: string, 1: array<string, array{old: mixed, new: mixed}>, 2: string|null}> $events event, changes, reason */
        $events = [];
        $assign = null;
        $unassign = null;

        switch ($action) {
            case 'assign':
                $technicianId = $fields->text('technician_id');
                $fields->done();
                $technician = $this->technicians->lock((string) $technicianId);
                $values['technician_id'] = $technician->getKey();
                $assign = (string) $technician->getKey();
                $events[] = ['work_order.assigned', ['technician_id' => ['old' => null, 'new' => $assign]], null];
                break;

            case 'unassign':
                $reason = $fields->text('reason');
                $fields->done();
                $history['reason'] = $reason;
                $values['technician_id'] = null;
                $unassign = $reason;
                $events[] = ['work_order.unassigned', ['technician_id' => ['old' => $order->technician_id, 'new' => null]], $reason];
                if ($from === 'scheduled') {
                    // T09: the technician and the appointment go together (T04 plus T08)
                    $values['scheduled_at'] = null;
                    $events[] = ['work_order.unscheduled', ['scheduled_at' => ['old' => $iso($order->scheduled_at), 'new' => null]], $reason];
                }
                break;

            case 'schedule':
            case 'reschedule_visit':
                $at = $fields->appointment('scheduled_at', $now);
                $reason = $action === 'reschedule_visit' ? $fields->text('reason') : null;
                $fields->done();
                $changes = ['scheduled_at' => ['old' => $iso($order->scheduled_at), 'new' => $iso($at)]];
                $values['scheduled_at'] = $at;
                if (isset($body['estimated_duration_minutes']) && (int) $body['estimated_duration_minutes'] !== $order->estimated_duration_minutes) {
                    $values['estimated_duration_minutes'] = (int) $body['estimated_duration_minutes'];
                    $changes['estimated_duration_minutes'] = ['old' => $order->estimated_duration_minutes, 'new' => $values['estimated_duration_minutes']];
                }
                if ($action === 'reschedule_visit') {
                    // T15: the wait is over (its reason stays in the history row of T11)
                    $values['waiting_reason'] = null;
                    $values['waiting_note'] = null;
                    $history['reason'] = $reason;
                }
                $events[] = ['work_order.scheduled', $changes, $reason];
                break;

            case 'unschedule':
                $reason = $fields->text('reason');
                $fields->done();
                $history['reason'] = $reason;
                $values['scheduled_at'] = null;
                $events[] = ['work_order.unscheduled', ['scheduled_at' => ['old' => $iso($order->scheduled_at), 'new' => null]], $reason];
                break;

            case 'start':
                // BR-WO-34: the first time only; a visit that was scheduled keeps its `scheduled_at` (T07)
                $values['first_started_at'] = $order->first_started_at ?? $now;
                break;

            case 'pause':
                $reasonOfWait = $fields->choice('waiting_reason');
                $note = $fields->optionalText('note');
                if ($reasonOfWait === 'other' && $note === null) {
                    $fields->fail('note', 'required');
                }
                $fields->done();
                $values['waiting_reason'] = $reasonOfWait;
                $values['waiting_note'] = $note;
                $history['waiting_reason'] = $reasonOfWait;
                $history['note'] = $note;
                break;

            case 'resume':
                $values['waiting_reason'] = null;
                $values['waiting_note'] = null;
                break;

            case 'complete':
                $summary = $fields->text('result_summary', 10);
                $outcome = $fields->choice('outcome');
                $fields->done();
                $values += ['result_summary' => $summary, 'outcome' => $outcome, 'completed_at' => $now];
                $history['outcome'] = $outcome;
                break;

            case 'close':
                $history['note'] = $fields->optionalText('note');
                $values += ['closed_at' => $now, 'closed_by' => (string) $actor->getKey()];
                break;

            case 'reopen':
                $reason = $fields->text('reason');
                $fields->done();
                $history['reason'] = $reason;
                // The earlier result stays on the order and the earlier `completed_at` goes to the history (BR-WO-34)
                $values += ['completed_at' => null, 'reopen_count' => $order->reopen_count + 1];
                $events[] = ['work_order.reopened', ['reopen_count' => ['old' => $order->reopen_count, 'new' => $order->reopen_count + 1]], $reason];
                break;

            case 'cancel':
                $reason = $fields->text('reason', 10);
                $fields->done();
                $history['reason'] = $reason;
                // The technician stays; a pause that was open is over, and its reason is in the history
                $values += ['cancelled_at' => $now, 'cancelled_by' => (string) $actor->getKey(), 'waiting_reason' => null, 'waiting_note' => null];
                break;
        }

        $order->forceFill($values)->save();

        if ($assign !== null) {
            WorkOrderAssignment::query()->create(['work_order_id' => $order->getKey(), 'technician_id' => $assign, 'assigned_at' => $now, 'assigned_by' => (string) $actor->getKey()]);
        }
        if ($unassign !== null) {
            $this->closeAssignment($order, $actor, $now, $unassign);
        }

        WorkOrderStatusHistory::query()->create([
            'work_order_id' => $order->getKey(),
            'transition_code' => $code,
            'from_status' => $from,
            'to_status' => $to,
            'actor_user_id' => (string) $actor->getKey(),
            'actor_type' => 'user',
            'occurred_at' => $now,
            'request_id' => $this->requestId(),
            ...$history,
        ]);

        foreach ($events as [$event, $changes, $why]) {
            $this->audit->handle($event, (string) $order->getKey(), $changes, reason: $why, occurredAt: $now);
        }
    }

    /** The current assignment ends (T04, T09): the one row without `unassigned_at` of the order. */
    private function closeAssignment(WorkOrder $order, User $actor, CarbonImmutable $now, string $reason): void
    {
        WorkOrderAssignment::query()->where('work_order_id', $order->getKey())->whereNull('unassigned_at')
            ->update(['unassigned_at' => $now->format('Y-m-d H:i:s.uP'), 'unassigned_by' => (string) $actor->getKey(), 'end_reason' => $reason]);
    }

    private function requestId(): ?string
    {
        $id = $this->request->attributes->get('request_id');

        return is_string($id) ? $id : null;
    }
}
