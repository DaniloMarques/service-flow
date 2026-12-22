<?php

namespace App\Modules\WorkOrders\Support;

/**
 * THE matrix of the workflow: the 18 transitions of the MVP (business-rules.md 7.6.2, data-model.md 6.2, conventions.md 16.2) written once.
 * Nothing else in the code repeats a pair of statuses or a permission of a transition: the Actions, `allowed_actions`, the routes and the
 * tests read it. `WorkflowMatrixTest` compares it to business-rules.md, to the table of data-model.md and to the CHECK of the database,
 * so a change here that the documents or the migration do not follow fails the build.
 *
 * Each transition: its `action` (the discriminator of the body of `POST /work-orders/{id}/transitions`), the origin and the destination, and the
 * permissions the user needs, ALL of them (T09 needs two). T19 (open to scheduled in one step) is a future version and is not here: it is a 409.
 * The actions that do not change the status (E01 reassign, E02 reschedule, E04 result, E03 edit) have their own routes and are listed in
 * `OTHER_ACTIONS`, only so that `allowed_actions` can name them.
 */
final class Workflow
{
    /** @var array<string, array{action: string, from: string, to: string, permissions: list<string>}> */
    public const TRANSITIONS = [
        'T01' => ['action' => 'assign', 'from' => 'open', 'to' => 'assigned', 'permissions' => ['work_orders.assign']],
        'T02' => ['action' => 'cancel', 'from' => 'open', 'to' => 'cancelled', 'permissions' => ['work_orders.cancel']],
        'T03' => ['action' => 'schedule', 'from' => 'assigned', 'to' => 'scheduled', 'permissions' => ['schedule.manage']],
        'T04' => ['action' => 'unassign', 'from' => 'assigned', 'to' => 'open', 'permissions' => ['work_orders.assign']],
        'T05' => ['action' => 'start', 'from' => 'assigned', 'to' => 'in_progress', 'permissions' => ['work_orders.update_status']],
        'T06' => ['action' => 'cancel', 'from' => 'assigned', 'to' => 'cancelled', 'permissions' => ['work_orders.cancel']],
        'T07' => ['action' => 'start', 'from' => 'scheduled', 'to' => 'in_progress', 'permissions' => ['work_orders.update_status']],
        'T08' => ['action' => 'unschedule', 'from' => 'scheduled', 'to' => 'assigned', 'permissions' => ['schedule.manage']],
        'T09' => ['action' => 'unassign', 'from' => 'scheduled', 'to' => 'open', 'permissions' => ['work_orders.assign', 'schedule.manage']],
        'T10' => ['action' => 'cancel', 'from' => 'scheduled', 'to' => 'cancelled', 'permissions' => ['work_orders.cancel']],
        'T11' => ['action' => 'pause', 'from' => 'in_progress', 'to' => 'waiting', 'permissions' => ['work_orders.update_status']],
        'T12' => ['action' => 'complete', 'from' => 'in_progress', 'to' => 'completed', 'permissions' => ['work_orders.update_status']],
        'T13' => ['action' => 'cancel', 'from' => 'in_progress', 'to' => 'cancelled', 'permissions' => ['work_orders.cancel']],
        'T14' => ['action' => 'resume', 'from' => 'waiting', 'to' => 'in_progress', 'permissions' => ['work_orders.update_status']],
        'T15' => ['action' => 'reschedule_visit', 'from' => 'waiting', 'to' => 'scheduled', 'permissions' => ['schedule.manage']],
        'T16' => ['action' => 'cancel', 'from' => 'waiting', 'to' => 'cancelled', 'permissions' => ['work_orders.cancel']],
        'T17' => ['action' => 'close', 'from' => 'completed', 'to' => 'closed', 'permissions' => ['work_orders.close']],
        'T18' => ['action' => 'reopen', 'from' => 'completed', 'to' => 'in_progress', 'permissions' => ['work_orders.reopen']],
    ];

    /**
     * The actions that leave the status as it is, with the statuses that admit them and the permission they need (any of the list):
     * `reassign` (E01), `reschedule` (E02) and `update_result` (E04), and the four of the cards of the order. `edit` (E03) has its statuses in `EditableFields`.
     *
     * @var array<string, array{statuses: list<string>, permissions: list<string>}>
     */
    public const OTHER_ACTIONS = [
        'reassign' => ['statuses' => ['assigned', 'scheduled', 'waiting'], 'permissions' => ['work_orders.assign']],
        'reschedule' => ['statuses' => ['scheduled'], 'permissions' => ['schedule.manage']],
        'update_result' => ['statuses' => ['in_progress', 'waiting', 'completed'], 'permissions' => ['work_orders.update_status', 'work_orders.update']],
        // The cards of the order: a comment and an attachment in any status that is not terminal (BR-WO-31), a material only from the visit on.
        // `manage_attachments` is to remove the attachment of someone else (`work_orders.update`); the author removes his own with `attach`.
        'comment' => ['statuses' => WorkOrderStatuses::WRITABLE, 'permissions' => ['work_orders.comment']],
        'attach' => ['statuses' => WorkOrderStatuses::WRITABLE, 'permissions' => ['work_orders.attach']],
        'manage_attachments' => ['statuses' => WorkOrderStatuses::WRITABLE, 'permissions' => ['work_orders.update']],
        'register_material' => ['statuses' => WorkOrderStatuses::MATERIALS, 'permissions' => ['work_orders.materials']],
    ];

    /** The names of `allowed_actions`, in the order of the contract (`WorkOrderActionName`). */
    public const ACTION_ORDER = [
        'assign', 'schedule', 'unassign', 'unschedule', 'start', 'pause', 'resume', 'complete', 'reschedule_visit', 'close', 'cancel', 'reopen',
        'reassign', 'reschedule', 'edit', 'update_result', 'comment', 'attach', 'manage_attachments', 'register_material',
    ];

    /**
     * The actions of `POST /work-orders/{id}/transitions`: the discriminator of its body.
     *
     * @return list<string>
     */
    public static function actions(): array
    {
        return array_values(array_unique(array_column(self::TRANSITIONS, 'action')));
    }

    /** The code (T01 to T18) of the action in a status, or null when the pair is not in the matrix (409 `invalid_status_transition`). */
    public static function resolve(string $action, string $status): ?string
    {
        foreach (self::TRANSITIONS as $code => $transition) {
            if ($transition['action'] === $action && $transition['from'] === $status) {
                return $code;
            }
        }

        return null;
    }

    /**
     * The permission that opens the action of the route, whatever the status: the one every transition of the action needs. T09 also needs
     * `schedule.manage`, which only the status shows (`permissionsOf`).
     */
    public static function routePermission(string $action): string
    {
        foreach (self::TRANSITIONS as $transition) {
            if ($transition['action'] === $action) {
                return $transition['permissions'][0];
            }
        }

        throw new \InvalidArgumentException("Unknown action [$action].");
    }

    /** @return list<string> every permission the transition needs */
    public static function permissionsOf(string $code): array
    {
        return self::TRANSITIONS[$code]['permissions'];
    }

    /**
     * What the interface may offer for an order in `$status` to a user who holds `$held` (permission codes): the actions of the matrix and the
     * ones without a change of status, in the order of the contract. A Technician holds `work_orders.update_status` only, and the order is
     * already one he sees (`own`), so the list is what he may do with it.
     *
     * @param  list<string>  $held
     * @return list<string>
     */
    public static function allowedActions(string $status, array $held): array
    {
        $allowed = [];

        foreach (self::TRANSITIONS as $transition) {
            if ($transition['from'] === $status && array_diff($transition['permissions'], $held) === []) {
                $allowed[$transition['action']] = true;
            }
        }
        foreach (self::OTHER_ACTIONS as $action => $rule) {
            if (in_array($status, $rule['statuses'], true) && array_intersect($rule['permissions'], $held) !== []) {
                $allowed[$action] = true;
            }
        }

        if (EditableFields::anyAllowed($status) && in_array('work_orders.update', $held, true)) {
            $allowed['edit'] = true;
        }

        return array_values(array_filter(self::ACTION_ORDER, fn (string $action): bool => isset($allowed[$action])));
    }

    /**
     * Every permission code that `allowedActions` may ask for.
     *
     * @return list<string>
     */
    public static function permissionCodes(): array
    {
        $codes = array_merge(...array_column(self::TRANSITIONS, 'permissions'), ...array_column(self::OTHER_ACTIONS, 'permissions'), ...[['work_orders.update']]);

        return array_values(array_unique($codes));
    }
}
