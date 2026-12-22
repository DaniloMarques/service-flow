<?php

namespace App\Modules\Customers\Contracts;

/**
 * What the customers need to know about their orders, without knowing the orders (WorkOrders depends on Customers, not the
 * other way round, ADR-0014). The work orders module binds the real implementation when `work_orders` exists; until then NoCustomerOrders answers
 * "no orders" and the archive is never blocked.
 */
interface CustomerOrderGuard
{
    /**
     * Orders of the customer that are not terminal: open, assigned, scheduled, in progress, waiting and completed (BR-CUS-12).
     * Up to 50 are listed; the total is the real count.
     *
     * @return array{orders: list<array{id: string, number: string, status: string}>, total: int}
     */
    public function blocking(string $customerId): array;

    /**
     * Orders from `open` to `waiting` (not `completed`) per customer, for the list of SCR-14; a customer without any is absent.
     *
     * @param  list<string>  $customerIds
     * @return array<string, int>
     */
    public function activeCounts(array $customerIds): array;
}
