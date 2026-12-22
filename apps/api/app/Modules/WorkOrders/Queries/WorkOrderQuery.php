<?php

namespace App\Modules\WorkOrders\Queries;

use App\Modules\Identity\Models\User;
use App\Modules\Identity\Rbac\PermissionChecker;
use App\Modules\Workforce\Models\Technician;
use App\Modules\WorkOrders\Models\WorkOrder;
use App\Modules\WorkOrders\Models\WorkOrderAttachment;
use App\Modules\WorkOrders\Models\WorkOrderComment;
use App\Modules\WorkOrders\Models\WorkOrderMaterial;
use App\Modules\WorkOrders\Models\WorkOrderStatusHistory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\JoinClause;

/**
 * The one place that reads orders for the screens: the row together with the names of the customer, service and technician (joins, so a
 * page is one query whatever its size, NFR-PERF-05) and the visibility of the user in the query itself (BR-PER-04, BR-PER-05). An order the
 * user may not see is not filtered out afterwards: it is never in the result, so it is not counted, not paged and not found by its id.
 *
 * Archived customers, addresses and services are joined as they are (an order keeps showing the name it was made with, BR-SVC-04). The
 * joins never read a column that the Technician must not get (document, internal notes, e-mail of the customer, price of the service).
 */
final class WorkOrderQuery
{
    public function __construct(private readonly PermissionChecker $permissions) {}

    /**
     * The orders as the list, the board and the histories show them.
     *
     * @return Builder<WorkOrder>
     */
    public function summaries(User $actor): Builder
    {
        $query = WorkOrder::query()
            ->join('customers', fn (JoinClause $join) => $join->on('customers.company_id', '=', 'work_orders.company_id')->on('customers.id', '=', 'work_orders.customer_id'))
            ->join('customer_addresses', fn (JoinClause $join) => $join->on('customer_addresses.company_id', '=', 'work_orders.company_id')->on('customer_addresses.id', '=', 'work_orders.address_id'))
            ->join('services', fn (JoinClause $join) => $join->on('services.company_id', '=', 'work_orders.company_id')->on('services.id', '=', 'work_orders.service_id'))
            ->leftJoin('technicians', fn (JoinClause $join) => $join->on('technicians.company_id', '=', 'work_orders.company_id')->on('technicians.id', '=', 'work_orders.technician_id'))
            ->leftJoin('users as technician_user', 'technician_user.id', '=', 'technicians.user_id')
            ->select([
                'work_orders.*',
                'customers.name as customer_name',
                'customers.type as customer_type',
                'customer_addresses.street as address_street',
                'customer_addresses.number as address_number',
                'customer_addresses.district as address_district',
                'customer_addresses.city as address_city',
                'customer_addresses.state as address_state',
                'services.name as service_name',
                'technician_user.name as technician_name',
            ]);

        return $this->visibleTo($query, $actor);
    }

    /**
     * The summary plus what only the detail of one order shows. Phone of the customer, the contact, the equipment and the
     * authorship: nothing here is more than the contract gives the Technician (BR-PER-06), and the e-mail of the contact is left to the presenter.
     *
     * @return Builder<WorkOrder>
     */
    public function details(User $actor): Builder
    {
        return $this->summaries($actor)
            ->leftJoin('customer_contacts', fn (JoinClause $join) => $join->on('customer_contacts.company_id', '=', 'work_orders.company_id')->on('customer_contacts.id', '=', 'work_orders.contact_id'))
            ->leftJoin('customer_assets', fn (JoinClause $join) => $join->on('customer_assets.company_id', '=', 'work_orders.company_id')->on('customer_assets.id', '=', 'work_orders.asset_id'))
            ->leftJoin('users as creator', 'creator.id', '=', 'work_orders.created_by')
            ->leftJoin('users as closer', 'closer.id', '=', 'work_orders.closed_by')
            ->leftJoin('users as canceller', 'canceller.id', '=', 'work_orders.cancelled_by')
            ->addSelect([
                'customers.phone as customer_phone',
                'customer_addresses.label as address_label',
                'customer_addresses.complement as address_complement',
                'customer_addresses.postal_code as address_postal_code',
                'customer_addresses.country as address_country',
                'customer_addresses.access_notes as address_access_notes',
                'services.description as service_description',
                'services.instructions as service_instructions',
                'customer_contacts.name as contact_name',
                'customer_contacts.role_title as contact_role_title',
                'customer_contacts.phone as contact_phone',
                'customer_contacts.email as contact_email',
                'customer_assets.asset_type as asset_type',
                'customer_assets.brand as asset_brand',
                'customer_assets.model as asset_model',
                'customer_assets.serial_number as asset_serial_number',
                'creator.name as created_by_name',
                'closer.name as closed_by_name',
                'canceller.name as cancelled_by_name',
            ])
            // The reason lives in the history row of the cancellation (T02, T06, T10, T13, T16), the one place that keeps it
            ->selectSub(
                WorkOrderStatusHistory::query()->select('reason')
                    ->whereColumn('work_order_status_history.work_order_id', 'work_orders.id')
                    ->where('work_order_status_history.to_status', 'cancelled')
                    ->orderByDesc('work_order_status_history.occurred_at')->limit(1),
                'cancellation_reason',
            )
            // The counts of the cards of SCR-10: the comments, and the attachments and materials that were not removed (rejected attachments included, they are listed)
            ->selectSub(WorkOrderComment::query()->selectRaw('count(*)')->whereColumn('work_order_comments.work_order_id', 'work_orders.id'), 'comments_count')
            ->selectSub(WorkOrderAttachment::query()->selectRaw('count(*)')->whereColumn('work_order_attachments.work_order_id', 'work_orders.id')->whereNull('work_order_attachments.deleted_at'), 'attachments_count')
            ->selectSub(WorkOrderMaterial::query()->selectRaw('count(*)')->whereColumn('work_order_materials.work_order_id', 'work_orders.id')->whereNull('work_order_materials.deleted_at'), 'materials_count');
    }

    /**
     * Restricts a query of orders to the ones the user sees: all of the company (`all`), only the ones whose current assignment is the user's
     * technician profile (`own`), or none (no permission). Used by the lists, the board, the detail and the histories alike.
     *
     * @param  Builder<WorkOrder>  $query
     * @return Builder<WorkOrder>
     */
    public function visibleTo(Builder $query, User $actor): Builder
    {
        match ($this->permissions->scope($actor, 'work_orders.view')) {
            'all' => null,
            // An archived or inactive profile is still the profile of the user: the visibility follows the assignment, not the status of the profile
            'own' => $query->whereIn('work_orders.technician_id', Technician::withTrashed()->where('user_id', $actor->getKey())->select('id')),
            default => $query->whereRaw('false'),
        };

        return $query;
    }

    /** Whether the user sees every order of the company (`all`): what the board and the lists of customers and technicians need. */
    public function seesAll(User $actor): bool
    {
        return $this->permissions->scope($actor, 'work_orders.view') === 'all';
    }
}
