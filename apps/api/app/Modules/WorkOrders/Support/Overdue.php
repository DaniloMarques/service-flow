<?php

namespace App\Modules\WorkOrders\Support;

use Carbon\CarbonInterface;
use Illuminate\Contracts\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * The one definition of an overdue order (BR-WO-14, US-WO-35): a status from `open` to `waiting`, a deadline, and an instant that is
 * strictly after it (`due_at == now` is not overdue). The flag of the list and the detail (`is`), the tab "Atrasadas" and the counters
 * of the dashboard (`scope`, `condition`) all read it, so the badge, the list and the number of the panel cannot disagree.
 */
final class Overdue
{
    public static function is(string $status, ?CarbonInterface $dueAt, CarbonInterface $now): bool
    {
        return in_array($status, WorkOrderStatuses::PENDING, true) && $dueAt !== null && $now->greaterThan($dueAt);
    }

    /**
     * Restricts a query of `work_orders` to the overdue ones.
     *
     * @template TBuilder of EloquentBuilder|QueryBuilder
     *
     * @param  TBuilder  $query
     * @return TBuilder
     */
    public static function scope(EloquentBuilder|QueryBuilder $query, CarbonInterface $now): EloquentBuilder|QueryBuilder
    {
        return $query->whereIn('work_orders.status', WorkOrderStatuses::PENDING)
            ->whereNotNull('work_orders.due_at')
            ->where('work_orders.due_at', '<', $now);
    }

    /** The same rule as a SQL condition for `count(*) filter (where ...)`: the bindings follow the text. */
    public static function condition(): string
    {
        return "work_orders.status in ('open','assigned','scheduled','in_progress','waiting') and work_orders.due_at is not null and work_orders.due_at < ?";
    }
}
