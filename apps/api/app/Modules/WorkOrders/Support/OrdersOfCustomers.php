<?php

namespace App\Modules\WorkOrders\Support;

use App\Modules\Customers\Contracts\CustomerOrderGuard;
use App\Modules\WorkOrders\Models\WorkOrder;

/**
 * What the customers need to know about their orders (the port of Customers, bound by WorkOrdersServiceProvider): the orders that stop the
 * archive (BR-CUS-12: from `open` to `completed`, so an order that is done but not closed still counts) and the count of the pending ones
 * for the list of SCR-14 (`completed` is no longer "active" there). The archive reads them only after it holds the lock of the customer.
 */
final class OrdersOfCustomers implements CustomerOrderGuard
{
    private const LIST_LIMIT = 50;

    public function blocking(string $customerId): array
    {
        $query = WorkOrder::query()->where('customer_id', $customerId)->whereIn('status', WorkOrderStatuses::BLOCKS_CUSTOMER);

        return [
            'orders' => (clone $query)->orderByDesc('number_seq')->limit(self::LIST_LIMIT)->get(['id', 'number', 'status'])
                ->map(fn (WorkOrder $order): array => ['id' => (string) $order->getKey(), 'number' => $order->number, 'status' => $order->status])->all(),
            'total' => $query->count(),
        ];
    }

    public function activeCounts(array $customerIds): array
    {
        if ($customerIds === []) {
            return [];
        }

        return WorkOrder::query()->selectRaw('customer_id, count(*) as total')
            ->whereIn('customer_id', $customerIds)->whereIn('status', WorkOrderStatuses::PENDING)
            ->groupBy('customer_id')->pluck('total', 'customer_id')->map(fn ($total): int => (int) $total)->all();
    }
}
