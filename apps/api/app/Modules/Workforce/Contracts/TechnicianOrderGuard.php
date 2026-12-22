<?php

namespace App\Modules\Workforce\Contracts;

/**
 * What the technicians need to know about their orders, without knowing the orders (WorkOrders depends on Workforce, not the other
 * way round, ADR-0014). The orders package binds the real implementation when `work_orders` exists; until then
 * NoTechnicianOrders answers "no orders" and a technician is never blocked.
 */
interface TechnicianOrderGuard
{
    /**
     * Orders assigned to the technician in `assigned`, `scheduled`, `in_progress` or `waiting` (BR-TEC-03). Up to 50 are listed; the
     * total is the real count.
     *
     * @return array{orders: list<array{id: string, number: string, status: string}>, total: int}
     */
    public function blocking(string $technicianId): array;

    /**
     * The same orders, counted per technician, for the list of SCR-18 (`active_orders_count`); a technician without any is absent.
     *
     * @param  list<string>  $technicianIds
     * @return array<string, int>
     */
    public function activeCounts(array $technicianIds): array;
}
