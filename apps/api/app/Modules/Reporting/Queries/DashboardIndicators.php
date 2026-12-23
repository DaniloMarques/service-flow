<?php

namespace App\Modules\Reporting\Queries;

use App\Modules\Identity\Models\User;
use App\Modules\Reporting\Support\DashboardFilters;
use App\Modules\WorkOrders\Models\WorkOrder;
use App\Modules\WorkOrders\Queries\WorkOrderListing;
use App\Modules\WorkOrders\Queries\WorkOrderQuery;
use App\Modules\WorkOrders\Support\Overdue;
use App\Modules\WorkOrders\Support\WorkOrderStatuses;
use App\Support\Http\Instant;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * The indicators of the panel (BR-DASH-01 to 04): ONE aggregate query for every counter and ONE for the five orders that are overdue for the longest,
 * whatever the volume (BR-DASH-12). Both read the orders through the visibility of the user (`WorkOrderQuery::visibleTo`: the Technician only has the ones that
 * are his now) and through the filters of the list (`WorkOrderListing::apply`), so a cell of the panel and the list it opens count the same orders.
 * Overdue is `Overdue` (BR-WO-14); "completed" is `completed` and `closed` with `completed_at` inside the period (a reopened order has no `completed_at`
 * and does not count until it is completed again). Counts only: nothing in here is money (BR-PER-07).
 */
final class DashboardIndicators
{
    private const OPEN = ['open', 'assigned', 'scheduled'];

    private const IN_PROGRESS = ['in_progress', 'waiting'];

    public function __construct(
        private readonly WorkOrderQuery $orders,
        private readonly WorkOrderListing $listing,
    ) {}

    /**
     * @return array<string, mixed> the `data` of the contract, `scope` and `generated_at` included
     */
    public function compute(User $actor, DashboardFilters $filters, string $scope): array
    {
        $now = CarbonImmutable::now();
        $counts = $this->counts($actor, $filters, $now);

        $byStatus = fn (array $statuses): array => array_combine($statuses, array_map(fn (string $status): int => (int) $counts[$status], $statuses));

        return [
            'scope' => $scope,
            'period' => ['from' => $filters->from, 'to' => $filters->to, 'timezone' => $filters->timezone],
            'generated_at' => Instant::format($now),
            'open' => ['total' => $this->sum($counts, self::OPEN), 'by_status' => $byStatus(self::OPEN)],
            'in_progress' => ['total' => $this->sum($counts, self::IN_PROGRESS), 'by_status' => $byStatus(self::IN_PROGRESS)],
            'completed' => ['total' => (int) $counts['completed_in_period']],
            'overdue' => [
                'total' => (int) $counts['overdue'],
                'without_due_date_total' => (int) $counts['without_due_date'],
                'longest_overdue' => $this->longestOverdue($actor, $filters, $now),
            ],
            'active_by_status' => $byStatus([...self::OPEN, ...self::IN_PROGRESS]),
        ];
    }

    /** @return array<string, int|string> */
    private function counts(User $actor, DashboardFilters $filters, CarbonImmutable $now): array
    {
        $pending = $this->quoted(WorkOrderStatuses::PENDING);
        $finished = $this->quoted(WorkOrderStatuses::FINISHED);
        $start = $filters->start();
        $end = $filters->end();

        $query = WorkOrder::query();
        $this->orders->visibleTo($query, $actor);
        $this->listing->apply($query, $filters->orderFilters(), $actor);

        // Only the rows that can count: the active ones (partial indexes on the status) or the finished ones of the period
        $query->where(function (Builder $rows) use ($pending, $finished, $start, $end): void {
            $rows->whereRaw("work_orders.status in ($pending)")
                ->orWhere(fn (Builder $done) => $done->whereRaw("work_orders.status in ($finished)")->where('work_orders.completed_at', '>=', $start)->where('work_orders.completed_at', '<', $end));
        });

        $selects = [];
        $bindings = [];
        foreach ([...self::OPEN, ...self::IN_PROGRESS] as $status) {
            $selects[] = "count(*) filter (where work_orders.status = '$status') as $status";
        }
        $selects[] = "count(*) filter (where work_orders.status in ($finished) and work_orders.completed_at >= ? and work_orders.completed_at < ?) as completed_in_period";
        array_push($bindings, $start, $end);
        $selects[] = 'count(*) filter (where '.Overdue::condition().') as overdue';
        $bindings[] = $now;
        $selects[] = "count(*) filter (where work_orders.status in ($pending) and work_orders.due_at is null) as without_due_date";

        $row = $query->selectRaw(implode(', ', $selects), $bindings)->toBase()->first();

        return (array) $row;
    }

    /** @return list<array{id: string, number: string, customer_name: string, due_at: string, overdue_minutes: int}> */
    private function longestOverdue(User $actor, DashboardFilters $filters, CarbonImmutable $now): array
    {
        // The five first, from the table alone (the partial index of the deadline orders them), then their names: the joins touch five rows, not every overdue order
        $ids = WorkOrder::query();
        $this->orders->visibleTo($ids, $actor);
        $this->listing->apply($ids, $filters->orderFilters(), $actor);
        $ids = Overdue::scope($ids, $now)->orderBy('work_orders.due_at')->orderBy('work_orders.number_seq')->limit(5)->pluck('work_orders.id')->all();
        if ($ids === []) {
            return [];
        }

        $query = $this->orders->summaries($actor)->whereIn('work_orders.id', $ids);

        return $query->reorder()->orderBy('work_orders.due_at')->orderBy('work_orders.number_seq')->limit(5)->get()
            ->map(fn (WorkOrder $order): array => [
                'id' => (string) $order->getKey(),
                'number' => $order->number,
                'customer_name' => (string) $order->getAttribute('customer_name'),
                'due_at' => Instant::format($order->due_at),
                'overdue_minutes' => max(1, (int) $order->due_at->diffInMinutes($now, true)),
            ])->all();
    }

    /**
     * @param  array<string, int|string>  $counts
     * @param  list<string>  $statuses
     */
    private function sum(array $counts, array $statuses): int
    {
        return array_sum(array_map(fn (string $status): int => (int) $counts[$status], $statuses));
    }

    /** @param  list<string>  $statuses  constants of this code, never input */
    private function quoted(array $statuses): string
    {
        return implode(',', array_map(fn (string $status): string => "'$status'", $statuses));
    }
}
