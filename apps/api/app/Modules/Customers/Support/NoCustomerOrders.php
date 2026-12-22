<?php

namespace App\Modules\Customers\Support;

use App\Modules\Customers\Contracts\CustomerOrderGuard;

/** The orders do not exist yet: no customer has one. */
final class NoCustomerOrders implements CustomerOrderGuard
{
    public function blocking(string $customerId): array
    {
        return ['orders' => [], 'total' => 0];
    }

    public function activeCounts(array $customerIds): array
    {
        return [];
    }
}
