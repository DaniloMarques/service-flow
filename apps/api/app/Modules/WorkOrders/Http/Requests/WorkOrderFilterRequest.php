<?php

namespace App\Modules\WorkOrders\Http\Requests;

use App\Support\Http\Listing\ListRequest;

/**
 * The filters that every list of orders shares (`GET /work-orders`, the history of a customer, the history of a technician): the search by
 * number or customer, the status and priority (several, separated by comma), the technician and the service. A value outside the scale is a 422
 * on the field (conventions.md 5), and an id of another company is only a list that happens to be empty (ISO-30).
 */
abstract class WorkOrderFilterRequest extends ListRequest
{
    /** @return array<string, mixed> */
    protected function filterRules(): array
    {
        return [...OrderFilterRules::common(), 'status' => OrderFilterRules::status()];
    }

    /**
     * The filters as the queries read them: the lists as arrays, the text trimmed.
     *
     * @return array<string, mixed>
     */
    public function orderFilters(): array
    {
        return OrderFilterRules::parsed($this->filters());
    }
}
