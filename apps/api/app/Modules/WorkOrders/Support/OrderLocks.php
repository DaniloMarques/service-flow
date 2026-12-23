<?php

namespace App\Modules\WorkOrders\Support;

use App\Modules\Customers\Models\Customer;
use App\Modules\Identity\Models\User;
use App\Modules\WorkOrders\Models\WorkOrder;
use App\Modules\WorkOrders\Policies\WorkOrderPolicy;
use App\Modules\WorkOrders\Queries\WorkOrderLookup;
use App\Support\Http\ProblemException;
use Illuminate\Support\Str;

/**
 * The first two locks of every action of the workflow, in the global order of the global lock order (customer, order, link, profile): the customer
 * of the order in SHARED mode, then the row of the order. The customer comes first because its archive and the changes of its parts take it
 * exclusively before they look at the orders; taking it first here keeps every action that touches an order in the same order as the creation
 * and the edition (`CreateWorkOrder`, `UpdateWorkOrder`). The link and the profile of a technician (`AssignableTechnicians`) come after, and
 * only for the actions that give the order to someone.
 *
 * The order is read once without a lock only to learn which customer to lock; if another edition moved the order to another customer in
 * between (only possible while `open`), the new customer is locked too, which cannot wait for an order and so cannot deadlock.
 */
final class OrderLocks
{
    public function __construct(private readonly WorkOrderLookup $lookup, private readonly WorkOrderPolicy $policy) {}

    /**
     * Call it inside the transaction of the action. The order that comes back is locked `FOR UPDATE` and is the state every later check reads.
     * The visibility is checked again on the locked row: the controller checked it before the transaction, and a reassignment may have
     * committed in between (BR-PER-04).
     *
     * @throws ProblemException 404
     */
    public function lock(string $workOrderId, User $actor): WorkOrder
    {
        if (! Str::isUuid($workOrderId)) {
            throw new ProblemException('not_found');
        }

        $peek = WorkOrder::query()->whereKey($workOrderId)->first() ?? throw new ProblemException('not_found');
        $this->customer($peek->customer_id);

        $order = $this->lookup->lock($workOrderId);
        if ($order->customer_id !== $peek->customer_id) {
            $this->customer($order->customer_id);
        }

        if (! $this->policy->view($actor, $order)) {
            throw new ProblemException('not_found');
        }

        return $order;
    }

    /** The customer, archived or not (an order outlives the archive of its customer only when it is over, and then it is read only anyway). */
    private function customer(string $customerId): void
    {
        Customer::withTrashed()->whereKey($customerId)->sharedLock()->first();
    }
}
