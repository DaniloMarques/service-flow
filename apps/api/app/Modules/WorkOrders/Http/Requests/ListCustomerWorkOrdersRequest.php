<?php

namespace App\Modules\WorkOrders\Http\Requests;

/** Query of `GET /customers/{id}/work-orders` (listCustomerWorkOrders): the shared filters, without `customer_id` (it is the path) and without tabs. */
class ListCustomerWorkOrdersRequest extends WorkOrderFilterRequest
{
    protected function sortableFields(): array
    {
        return ['number', 'priority', 'scheduled_at', 'due_at', 'created_at'];
    }

    protected function defaultSort(): string
    {
        return '-number';
    }
}
