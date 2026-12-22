<?php

namespace App\Modules\WorkOrders\Http\Requests;

/** Query of `GET /technicians/{id}/work-orders` (listTechnicianWorkOrders): `relation` (current, previous or any), `status`, `sort`, `page`, `per_page`. */
class ListTechnicianWorkOrdersRequest extends WorkOrderFilterRequest
{
    protected function sortableFields(): array
    {
        return ['number', 'priority', 'scheduled_at', 'due_at', 'created_at'];
    }

    protected function defaultSort(): string
    {
        return '-number';
    }

    protected function filterRules(): array
    {
        return [
            'relation' => ['sometimes', 'string', 'in:current,previous,any'],
            'status' => OrderFilterRules::status(),
        ];
    }

    /** @return array<string, mixed> */
    public function orderFilters(): array
    {
        return OrderFilterRules::parsed($this->filters());
    }

    /** @return 'current'|'previous'|'any' */
    public function relation(): string
    {
        return (string) $this->validated('relation', 'any');
    }
}
