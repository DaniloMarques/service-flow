<?php

namespace App\Modules\WorkOrders\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Customers\Queries\CustomerLookup;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Rbac\PermissionChecker;
use App\Modules\WorkOrders\Http\Requests\ListCustomerWorkOrdersRequest;
use App\Modules\WorkOrders\Http\Resources\WorkOrderPresenter;
use App\Modules\WorkOrders\Queries\WorkOrderListing;
use App\Support\Http\Listing\PagedResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

/** `GET /customers/{customer_id}/work-orders` (BR-CUS-15): the orders of one customer. An archived customer is still readable. */
class CustomerWorkOrderController extends Controller
{
    public function index(ListCustomerWorkOrdersRequest $request, string $customerId, CustomerLookup $customers, WorkOrderListing $listing, PermissionChecker $permissions): JsonResponse
    {
        $actor = $request->user();
        assert($actor instanceof User);
        // The contract asks for both permissions (the route has `customers.view`): who may read customers but not orders is refused too
        Gate::forUser($actor)->authorize('work_orders.view');
        $customer = $customers->find($customerId);
        Gate::forUser($actor)->authorize('view', $customer);

        $page = $request->pageQuery();
        $presenter = WorkOrderPresenter::for($actor, $permissions);

        return PagedResponse::make(
            $listing->ofCustomer((string) $customer->getKey(), $request->orderFilters(), $page, $actor),
            $page,
            fn ($order): array => $presenter->summary($order),
            $request,
        );
    }
}
