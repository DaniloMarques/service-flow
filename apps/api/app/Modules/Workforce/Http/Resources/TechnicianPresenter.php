<?php

namespace App\Modules\Workforce\Http\Resources;

use App\Modules\Workforce\Models\Technician;
use App\Support\Http\Instant;

/**
 * A technician as the contract writes it. Needs `technician_name` (the join of `TechnicianLookup::base()`) and the `specialties`
 * relation. The e-mail of the user is not exposed here: the Dispatcher has no `users.view` (api-coverage C-12). Only the fields
 * of the MVP exist (BR-TEC-02).
 */
final class TechnicianPresenter
{
    /** @return array<string, mixed> */
    public static function technician(Technician $technician, int $activeOrders): array
    {
        return [
            'id' => (string) $technician->getKey(),
            'user_id' => $technician->user_id,
            'name' => (string) $technician->getAttribute('technician_name'),
            'phone' => $technician->phone,
            'specialties' => $technician->specialties->pluck('name')->all(),
            'is_active' => $technician->is_active,
            'active_orders_count' => $activeOrders,
            'archived_at' => Instant::formatOrNull($technician->deleted_at),
            'created_at' => Instant::format($technician->created_at),
            'updated_at' => Instant::format($technician->updated_at),
        ];
    }
}
