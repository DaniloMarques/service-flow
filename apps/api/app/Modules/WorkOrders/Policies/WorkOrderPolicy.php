<?php

namespace App\Modules\WorkOrders\Policies;

use App\Modules\Identity\Models\User;
use App\Modules\Identity\Rbac\PermissionChecker;
use App\Modules\Workforce\Models\Technician;
use App\Modules\WorkOrders\Models\WorkOrder;
use App\Modules\WorkOrders\Models\WorkOrderAttachment;
use App\Modules\WorkOrders\Support\Workflow;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Gate;

/**
 * What a user may do with an order of the active company (BR-PER-04, BR-PER-05, BR-PER-09). The route permission is the first check; this is
 * the second one, on the order that was found, so an Action called from any other entry point cannot skip it. Reading follows the scope of
 * `work_orders.view`: `all` (Owner, Administrator, Dispatcher) or `own` (the Technician, only the orders whose current assignment is his
 * profile). The ordinary order lookup already hides what the user may not see (404), so a refusal here is the defense in depth, not the
 * normal path: the answer to an order of someone else is 404 before any policy runs.
 */
final class WorkOrderPolicy
{
    public function __construct(private readonly PermissionChecker $permissions) {}

    public function view(Authenticatable $user, WorkOrder $order): bool
    {
        if (! $user instanceof User) {
            return false;
        }

        return match ($this->permissions->scope($user, 'work_orders.view')) {
            'all' => true,
            'own' => $order->technician_id !== null
                && Technician::withTrashed()->where('user_id', $user->getKey())->whereKey($order->technician_id)->exists(),
            default => false,
        };
    }

    public function update(Authenticatable $user, WorkOrder $order): bool
    {
        return $this->view($user, $order) && Gate::forUser($user)->allows('work_orders.update');
    }

    /**
     * An action of `POST /work-orders/{id}/transitions`: the order is visible to the user (404 otherwise, before this) and he holds the permission
     * of the action. `start`, `pause`, `resume` and `complete` need `work_orders.update_status`, which the Technician holds for his own orders only
     * (the visibility above); every other action is the office's. The second permission of T09 is read by the Action once the status shows it.
     */
    public function transition(Authenticatable $user, WorkOrder $order, string $action): bool
    {
        return $user instanceof User && $this->view($user, $order) && $this->permissions->allows($user, Workflow::routePermission($action));
    }

    /** E01: `work_orders.assign`. */
    public function reassign(Authenticatable $user, WorkOrder $order): bool
    {
        return $user instanceof User && $this->view($user, $order) && $this->permissions->allows($user, 'work_orders.assign');
    }

    /** E02: `schedule.manage`. */
    public function reschedule(Authenticatable $user, WorkOrder $order): bool
    {
        return $user instanceof User && $this->view($user, $order) && $this->permissions->allows($user, 'schedule.manage');
    }

    /** E04: `work_orders.update_status` (the Technician, only his orders) or `work_orders.update` (BR-WO-E04). */
    public function updateResult(Authenticatable $user, WorkOrder $order): bool
    {
        return $user instanceof User && $this->view($user, $order)
            && ($this->permissions->allows($user, 'work_orders.update_status') || $this->permissions->allows($user, 'work_orders.update'));
    }

    /** A comment (BR-WO-40): `work_orders.comment` on an order the user sees; the Technician's scope is the visibility of the order (`own`). */
    public function comment(Authenticatable $user, WorkOrder $order): bool
    {
        return $user instanceof User && $this->view($user, $order) && $this->permissions->allows($user, 'work_orders.comment');
    }

    /** Sending an attachment, and confirming one of his own (BR-WO-42): `work_orders.attach` on an order the user sees. */
    public function attach(Authenticatable $user, WorkOrder $order): bool
    {
        return $user instanceof User && $this->view($user, $order) && $this->permissions->allows($user, 'work_orders.attach');
    }

    /** Confirming the upload (BR-WO-42): only the person who created the attachment, and only with `work_orders.attach`. */
    public function confirmAttachment(Authenticatable $user, WorkOrder $order, WorkOrderAttachment $attachment): bool
    {
        return $this->attach($user, $order) && $attachment->uploaded_by === (string) $user->getAuthIdentifier();
    }

    /** Registering, editing and removing a material (BR-WO-44): `work_orders.materials` on an order the user sees. */
    public function materials(Authenticatable $user, WorkOrder $order): bool
    {
        return $user instanceof User && $this->view($user, $order) && $this->permissions->allows($user, 'work_orders.materials');
    }

    /** Removing an attachment (BR-WO-43): the author removes his own with `work_orders.attach`; `work_orders.update` removes any. */
    public function removeAttachment(Authenticatable $user, WorkOrder $order, WorkOrderAttachment $attachment): bool
    {
        if (! $user instanceof User || ! $this->view($user, $order)) {
            return false;
        }

        return $this->permissions->allows($user, 'work_orders.update')
            || ($this->permissions->allows($user, 'work_orders.attach') && $attachment->uploaded_by === (string) $user->getAuthIdentifier());
    }

    /** The board needs the visibility of the whole company (`all`): the Technician uses his own list. */
    public function viewBoard(Authenticatable $user): bool
    {
        return $user instanceof User && $this->permissions->scope($user, 'work_orders.view') === 'all';
    }
}
