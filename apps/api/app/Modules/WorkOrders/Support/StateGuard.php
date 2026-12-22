<?php

namespace App\Modules\WorkOrders\Support;

use App\Modules\Identity\Models\User;
use App\Modules\Identity\Rbac\PermissionChecker;
use App\Modules\WorkOrders\Models\WorkOrder;
use App\Support\Http\ProblemException;

/**
 * The 409s of the workflow, in the order of the contract (conventions.md 7, auth-authz.md 11), on the order that is LOCKED:
 *
 *  1. `work_order_locked`: `closed` and `cancelled` are read only, whatever the action and the expected status (BR-WO-31). It wins over the
 *     other two when they would also apply;
 *  2. `invalid_status_transition`: the status the client saw (`expected_status`) is not the current one (BR-WO-32), so nothing is written. This
 *     is also what a repeated transition answers: the first one already moved the status;
 *  3. `invalid_status_transition` again, when the pair (action, status) is not one of the 18 of the matrix (T19 included, which is a future version), or
 *     `action_not_allowed_in_status`, for the actions that do not change the status (reassign, reschedule, result) in a status that does not admit them.
 *
 * Every 409 carries `current_status`, the `action` and the `allowed_actions` of the user NOW, so the screen can reload and show what is left.
 */
final class StateGuard
{
    public function __construct(private readonly PermissionChecker $permissions) {}

    /**
     * An action of `POST /work-orders/{id}/transitions`: the code of the transition (T01 to T18).
     *
     * @throws ProblemException
     */
    public function transition(WorkOrder $order, User $actor, string $action, string $expected): string
    {
        $this->lockedOrDiverged($order, $actor, $action, $expected);

        return Workflow::resolve($action, $order->status) ?? throw $this->conflict('invalid_status_transition', $order, $actor, $action, $expected);
    }

    /**
     * An action that leaves the status as it is (`reassign`, `reschedule`, `update_result`).
     *
     * @param  list<string>  $statuses  the statuses that admit the action
     * @param  string|null  $expected  the status the client saw (optional for the result)
     *
     * @throws ProblemException
     */
    public function inStatus(WorkOrder $order, User $actor, string $action, array $statuses, ?string $expected): void
    {
        $this->lockedOrDiverged($order, $actor, $action, $expected);

        if (! in_array($order->status, $statuses, true)) {
            throw $this->conflict('action_not_allowed_in_status', $order, $actor, $action, $expected);
        }
    }

    private function lockedOrDiverged(WorkOrder $order, User $actor, string $action, ?string $expected): void
    {
        if (WorkOrderStatuses::isLocked($order->status)) {
            throw $this->conflict('work_order_locked', $order, $actor, $action, $expected);
        }
        if ($expected !== null && $expected !== $order->status) {
            throw $this->conflict('invalid_status_transition', $order, $actor, $action, $expected);
        }
    }

    private function conflict(string $code, WorkOrder $order, User $actor, string $action, ?string $expected): ProblemException
    {
        $held = array_values(array_filter(Workflow::permissionCodes(), fn (string $permission): bool => $this->permissions->allows($actor, $permission)));

        return new ProblemException($code, array_filter([
            'current_status' => $order->status,
            'expected_status' => $expected,
            'action' => $action,
            'allowed_actions' => Workflow::allowedActions($order->status, $held),
        ], fn (mixed $value): bool => $value !== null));
    }
}
