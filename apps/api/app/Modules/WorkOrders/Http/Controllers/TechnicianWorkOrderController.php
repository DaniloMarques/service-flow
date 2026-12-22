<?php

namespace App\Modules\WorkOrders\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Rbac\PermissionChecker;
use App\Modules\Workforce\Queries\TechnicianLookup;
use App\Modules\WorkOrders\Http\Requests\ListTechnicianWorkOrdersRequest;
use App\Modules\WorkOrders\Http\Resources\WorkOrderPresenter;
use App\Modules\WorkOrders\Queries\WorkOrderListing;
use App\Support\Http\Listing\PagedResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;

/**
 * `GET /technicians/{technician_id}/work-orders` (BR-TEC-04): the orders the technician has had, the current one and the previous ones. The
 * Technician reaches only his own profile (404 for any other, as everywhere in Workforce) and, in it, only the orders that are his now.
 */
class TechnicianWorkOrderController extends Controller
{
    public function index(ListTechnicianWorkOrdersRequest $request, string $technicianId, TechnicianLookup $technicians, WorkOrderListing $listing, PermissionChecker $permissions): JsonResponse
    {
        $actor = $request->user();
        assert($actor instanceof User);
        Gate::forUser($actor)->authorize('work_orders.view');
        $technician = $technicians->find($technicianId, $actor);
        Gate::forUser($actor)->authorize('view', $technician);

        $page = $request->pageQuery();
        $presenter = WorkOrderPresenter::for($actor, $permissions);

        return PagedResponse::make(
            $listing->ofTechnician((string) $technician->getKey(), $request->relation(), $request->orderFilters(), $page, $actor),
            $page,
            fn ($order): array => $presenter->technicianItem($order),
            $request,
        );
    }
}
