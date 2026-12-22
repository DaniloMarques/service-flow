<?php

namespace App\Modules\WorkOrders\Queries;

use App\Modules\Identity\Models\User;
use App\Modules\Tenancy\Models\Company;
use App\Modules\Tenancy\TenantContext;
use App\Modules\WorkOrders\Models\WorkOrder;
use App\Modules\WorkOrders\Models\WorkOrderAssignment;
use App\Modules\WorkOrders\Support\Overdue;
use App\Modules\WorkOrders\Support\WorkOrderStatuses;
use App\Support\Http\Listing\PageQuery;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * The lists of orders (US-WO-03, US-WO-05, US-CUS-08, US-TEC-05): the visibility of the user, the tab, the search, the filters and the order.
 * Every list is a paginated query of `WorkOrderQuery::summaries`, so the names come with the rows and the number of queries does not grow with
 * the page. `is_overdue` is BR-WO-14: a status from `open` to `waiting` with a `due_at` that has passed, measured against ONE instant per
 * request (the same that the presenter uses), never a status of its own.
 */
final class WorkOrderListing
{
    private const SORTS = [
        'number' => 'work_orders.number_seq',
        'priority' => 'work_orders.priority_weight',
        'scheduled_at' => 'work_orders.scheduled_at',
        'due_at' => 'work_orders.due_at',
        'created_at' => 'work_orders.created_at',
        'status_changed_at' => 'work_orders.status_changed_at',
    ];

    public function __construct(
        private readonly WorkOrderQuery $orders,
        private readonly TenantContext $tenant,
    ) {}

    /**
     * `GET /work-orders`.
     *
     * @param  array<string, mixed>  $filters  validated: view, search, status, priority, technician_id, customer_id, service_id, completed_from, completed_to
     * @return Builder<WorkOrder>
     */
    public function filtered(array $filters, PageQuery $page, User $actor): Builder
    {
        $query = $this->orders->summaries($actor);

        $this->view($query, (string) ($filters['view'] ?? 'all'));
        $this->apply($query, $filters, $actor);
        $this->completedBetween($query, $filters['completed_from'] ?? null, $filters['completed_to'] ?? null);
        $this->sort($query, $page);

        return $query;
    }

    /**
     * The orders of one customer (`GET /customers/{id}/work-orders`, BR-CUS-15): the same filters, restricted to the customer. Callers have
     * already shown that the customer is of the company; the visibility of the user is still in the query.
     *
     * @param  array<string, mixed>  $filters
     * @return Builder<WorkOrder>
     */
    public function ofCustomer(string $customerId, array $filters, PageQuery $page, User $actor): Builder
    {
        $query = $this->orders->summaries($actor)->where('work_orders.customer_id', $customerId);

        $this->apply($query, $filters, $actor);
        $this->sort($query, $page);

        return $query;
    }

    /**
     * The orders a technician has been responsible for (`GET /technicians/{id}/work-orders`, BR-TEC-04): the current one by the assignment
     * mirrored in the order, the previous ones by the closed intervals of `work_order_assignments`. `relation` is a column of the page.
     * Whoever does not see all the orders (the Technician) sees through `visibleTo` only the ones that are his now, so for him
     * `previous` is an empty list, as the contract says (the access ends with the assignment, BR-PER-04).
     *
     * @param  array<string, mixed>  $filters  validated: status
     * @param  'current'|'previous'|'any'  $relation
     * @return Builder<WorkOrder>
     */
    public function ofTechnician(string $technicianId, string $relation, array $filters, PageQuery $page, User $actor): Builder
    {
        $query = $this->orders->summaries($actor)->selectRaw('(work_orders.technician_id = ?) as is_current', [$technicianId]);

        $worked = WorkOrderAssignment::query()->select('work_order_assignments.work_order_id')->where('work_order_assignments.technician_id', $technicianId);
        match ($relation) {
            'current' => $query->where('work_orders.technician_id', $technicianId),
            'previous' => $query->whereIn('work_orders.id', $worked)->where(fn (Builder $q) => $q->whereNull('work_orders.technician_id')->orWhere('work_orders.technician_id', '<>', $technicianId)),
            default => $query->where(fn (Builder $q) => $q->where('work_orders.technician_id', $technicianId)->orWhereIn('work_orders.id', $worked)),
        };

        $this->apply($query, $filters, $actor);
        $this->sort($query, $page);

        return $query;
    }

    /**
     * The filters that the list, the board and the histories share. `view` and `completed_*` are not here: the board has no tabs and
     * no period.
     *
     * @param  Builder<WorkOrder>  $query
     * @param  array<string, mixed>  $filters
     */
    public function apply(Builder $query, array $filters, User $actor): void
    {
        if (isset($filters['status']) && $filters['status'] !== []) {
            $query->whereIn('work_orders.status', $filters['status']);
        }
        if (isset($filters['priority']) && $filters['priority'] !== []) {
            $query->whereIn('work_orders.priority', $filters['priority']);
        }
        foreach (['technician_id', 'customer_id', 'service_id'] as $field) {
            if (isset($filters[$field])) {
                $query->where('work_orders.'.$field, $filters[$field]);
            }
        }
        if (isset($filters['search']) && $filters['search'] !== '') {
            $this->search($query, (string) $filters['search'], $this->orders->seesAll($actor));
        }
    }

    /**
     * The tab. The office has all, the overdue ones (BR-WO-14) and the active ones without a deadline (BR-DASH-04); the Technician has the
     * ones he still works on and the ones that are done (the cancelled are in neither).
     *
     * @param  Builder<WorkOrder>  $query
     */
    private function view(Builder $query, string $view): void
    {
        match ($view) {
            'overdue' => Overdue::scope($query, CarbonImmutable::now()),
            'no_due_date' => $query->whereIn('work_orders.status', WorkOrderStatuses::PENDING)->whereNull('work_orders.due_at'),
            'active' => $query->whereIn('work_orders.status', WorkOrderStatuses::BLOCKS_TECHNICIAN),
            'completed' => $query->whereIn('work_orders.status', WorkOrderStatuses::FINISHED),
            default => null,
        };
    }

    /**
     * A number (`OS-2026-000123` whole, or `123` as the sequence) or a fragment of the name of the customer. A number never matches a
     * customer and a name never matches a number: the contract and `data-model.md` 7.17 keep them apart. The text is a trigram-style
     * LIKE over `customers.search_text` (name, trade name, e-mail and phone), the same text SCR-14 searches;.
     *
     * Whoever does not have `customers.view` (the Technician, `$seesContactData` false) searches the name only: the e-mail and the phone of the customer are not his to read (BR-PER-06), and a
     * search that matched them would let him guess them one fragment at a time.
     *
     * @param  Builder<WorkOrder>  $query
     */
    private function search(Builder $query, string $term, bool $seesContactData): void
    {
        if (preg_match('/^os-\d{4}-\d{6,18}$/i', $term) === 1) {
            $query->where('work_orders.number', strtoupper($term));

            return;
        }

        if (preg_match('/^\d+$/', $term) === 1) {
            // A bigint holds 19 digits; a longer number is the number of no order
            strlen($term) > 18 ? $query->whereRaw('false') : $query->where('work_orders.number_seq', (int) $term);

            return;
        }

        $like = '%'.addcslashes(mb_strtolower($term), '\\%_').'%';
        $seesContactData
            ? $query->where('customers.search_text', 'like', $like)
            : $query->whereRaw("lower(customers.name || ' ' || coalesce(customers.trade_name, '')) like ?", [$like]);
    }

    /**
     * Completed between two dates of the company (the cells of the dashboard, BR-DASH-03): the day starts and ends in the time zone of the company
     * and the instants are compared in UTC.
     *
     * @param  Builder<WorkOrder>  $query
     */
    private function completedBetween(Builder $query, mixed $from, mixed $to): void
    {
        if ($from === null && $to === null) {
            return;
        }

        $zone = (string) (Company::query()->whereKey($this->tenant->id())->value('timezone') ?? 'UTC');
        if (is_string($from)) {
            $query->where('work_orders.completed_at', '>=', CarbonImmutable::parse($from, $zone)->startOfDay()->utc());
        }
        if (is_string($to)) {
            $query->where('work_orders.completed_at', '<', CarbonImmutable::parse($to, $zone)->addDay()->startOfDay()->utc());
        }
    }

    /**
     * The order of the request, the `id` last in the direction of the first field (a page neither repeats nor skips an order). The dates sort
     * with the orders that have none at the end, whatever the direction, so "ordered by date" does not open with the unscheduled ones.
     *
     * @param  Builder<WorkOrder>  $query
     */
    private function sort(Builder $query, PageQuery $page): void
    {
        foreach ($page->sorts as $sort) {
            $column = self::SORTS[$sort['field']] ?? null;
            if ($column === null) {
                continue;
            }

            in_array($sort['field'], ['scheduled_at', 'due_at'], true)
                ? $query->orderByRaw("$column {$sort['direction']} nulls last")
                : $query->orderBy($column, $sort['direction']);
        }

        $query->orderBy('work_orders.id', $page->sorts[0]['direction'] ?? 'asc');
    }
}
