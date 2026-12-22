<?php

namespace App\Modules\WorkOrders\Queries;

use App\Modules\Identity\Models\User;
use App\Modules\Tenancy\TenantContext;
use App\Modules\WorkOrders\Models\WorkOrder;
use App\Modules\WorkOrders\Support\WorkOrderStatuses;
use App\Support\Http\Listing\CursorQuery;
use App\Support\Http\Listing\CursorResponse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * The read-only board of SCR-09 (US-WO-03, UX-26): one column per status with its total and its first cards, and "load more" by cursor
 * for each column. The board needs the visibility of the whole company, so the Technician never gets here (the controller refuses him with
 * a 403 before this class is called). The cards of a column are ordered by the weight of the priority and the number, both descending, with the
 * `id` last: the urgent ones first, the newest first among equals (the index `work_orders_by_status` serves the column, the sort is
 * over a few hundred rows of one status).
 *
 * The cursor of a column is bound to the company and to the status: a cursor of another column or of another company is refused as a
 * forged one (422 on `cursor`), although the query is what keeps the data of other companies out.
 */
final class WorkOrderBoard
{
    private const ORDER = [['work_orders.priority_weight', 'desc'], ['work_orders.number_seq', 'desc'], ['work_orders.id', 'desc']];

    public function __construct(
        private readonly WorkOrderQuery $orders,
        private readonly WorkOrderListing $listing,
        private readonly TenantContext $tenant,
    ) {}

    /**
     * The columns of the board.
     *
     * @param  array<string, mixed>  $filters  validated: search, priority, technician_id, customer_id, service_id
     * @return list<array{status: string, total: int, rows: Collection<int, WorkOrder>, next_cursor: string|null}>
     */
    public function columns(array $filters, int $limit, bool $includeClosed, User $actor): array
    {
        $statuses = $includeClosed ? WorkOrderStatuses::ALL : array_slice(WorkOrderStatuses::ALL, 0, 6);
        $totals = $this->totals($filters, $actor);

        $columns = [];
        foreach ($statuses as $status) {
            $slice = CursorResponse::slice($this->column($status, $filters, $actor), self::ORDER, new CursorQuery($limit, null), $this->bind($status));
            $columns[] = ['status' => $status, 'total' => $totals[$status] ?? 0, 'rows' => $slice['rows'], 'next_cursor' => $slice['next_cursor']];
        }

        return $columns;
    }

    /**
     * One column from a cursor ("load more").
     *
     * @param  array<string, mixed>  $filters
     * @return array{total: int, rows: Collection<int, WorkOrder>, has_more: bool, next_cursor: string|null}
     */
    public function more(string $status, array $filters, CursorQuery $page, User $actor): array
    {
        $slice = CursorResponse::slice($this->column($status, $filters, $actor), self::ORDER, $page, $this->bind($status));

        return ['total' => $this->totals($filters, $actor)[$status] ?? 0, ...$slice];
    }

    /**
     * The cards of one status, with the filters of the board.
     *
     * @param  array<string, mixed>  $filters
     * @return Builder<WorkOrder>
     */
    private function column(string $status, array $filters, User $actor): Builder
    {
        $query = $this->orders->summaries($actor)->where('work_orders.status', $status);
        $this->listing->apply($query, $filters, $actor);

        return $query;
    }

    /**
     * The count of each status under the filters, in one query.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, int>
     */
    private function totals(array $filters, User $actor): array
    {
        $query = $this->orders->summaries($actor);
        $this->listing->apply($query, $filters, $actor);

        return $query->reorder()->select('work_orders.status')->selectRaw('count(*) as total')->groupBy('work_orders.status')
            ->pluck('total', 'status')->map(fn ($total): int => (int) $total)->all();
    }

    private function bind(string $status): string
    {
        return $this->tenant->id().'|board|'.$status;
    }
}
