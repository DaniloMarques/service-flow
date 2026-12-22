<?php

namespace App\Modules\WorkOrders\Support;

use App\Modules\Workforce\Contracts\TechnicianOrderGuard;
use App\Modules\WorkOrders\Models\WorkOrder;

/**
 * What the technicians need to know about their orders (the port of Workforce, bound by WorkOrdersServiceProvider): the orders the technician
 * still has to work on, from `assigned` to `waiting` (BR-TEC-03; `completed` does not stop a deactivation). The keys are ids of the
 * technician PROFILE, the id `work_orders.technician_id` points at. The actions read them only after they hold the locks of the link and
 * of the profile (the global lock order).
 */
final class OrdersOfTechnicians implements TechnicianOrderGuard
{
    private const LIST_LIMIT = 50;

    public function blocking(string $technicianId): array
    {
        $query = WorkOrder::query()->where('technician_id', $technicianId)->whereIn('status', WorkOrderStatuses::BLOCKS_TECHNICIAN);

        return [
            'orders' => (clone $query)->orderByDesc('number_seq')->limit(self::LIST_LIMIT)->get(['id', 'number', 'status'])
                ->map(fn (WorkOrder $order): array => ['id' => (string) $order->getKey(), 'number' => $order->number, 'status' => $order->status])->all(),
            'total' => $query->count(),
        ];
    }

    public function activeCounts(array $technicianIds): array
    {
        if ($technicianIds === []) {
            return [];
        }

        return WorkOrder::query()->selectRaw('technician_id, count(*) as total')
            ->whereIn('technician_id', $technicianIds)->whereIn('status', WorkOrderStatuses::BLOCKS_TECHNICIAN)
            ->groupBy('technician_id')->pluck('total', 'technician_id')->map(fn ($total): int => (int) $total)->all();
    }
}
