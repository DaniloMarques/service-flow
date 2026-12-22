<?php

namespace App\Modules\WorkOrders\Queries;

use App\Modules\Identity\Models\User;
use App\Modules\WorkOrders\Models\WorkOrder;
use App\Support\Http\ProblemException;
use Illuminate\Support\Str;

/**
 * Finds an order of the active company that the user sees. The tenant scope fixes the company and the visibility is in the query, so an
 * order of another company, an order that does not exist and an order of another technician are the same plain 404 (BR-TEN-04, BR-PER-04).
 * An order that is closed or cancelled is still readable (BR-WO-31).
 */
final class WorkOrderLookup
{
    public function __construct(private readonly WorkOrderQuery $orders) {}

    /** @throws ProblemException 404 when the id is malformed, unknown, of another company or of another technician */
    public function find(string $workOrderId, User $actor): WorkOrder
    {
        if (! Str::isUuid($workOrderId)) {
            throw new ProblemException('not_found');
        }

        return $this->orders->details($actor)->where('work_orders.id', $workOrderId)->first() ?? throw new ProblemException('not_found');
    }

    /**
     * The row of the order, locked (inside a transaction). For the actions of the workflow, which come after `find` has shown the
     * user that the order is visible to him.
     *
     * @throws ProblemException 404
     */
    public function lock(string $workOrderId): WorkOrder
    {
        if (! Str::isUuid($workOrderId)) {
            throw new ProblemException('not_found');
        }

        return WorkOrder::query()->whereKey($workOrderId)->lockForUpdate()->first() ?? throw new ProblemException('not_found');
    }
}
