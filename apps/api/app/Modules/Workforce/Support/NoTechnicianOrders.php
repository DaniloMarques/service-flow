<?php

namespace App\Modules\Workforce\Support;

use App\Modules\Workforce\Contracts\TechnicianOrderGuard;

/** The orders do not exist yet: no technician has one. */
final class NoTechnicianOrders implements TechnicianOrderGuard
{
    public function blocking(string $technicianId): array
    {
        return ['orders' => [], 'total' => 0];
    }

    public function activeCounts(array $technicianIds): array
    {
        return [];
    }
}
