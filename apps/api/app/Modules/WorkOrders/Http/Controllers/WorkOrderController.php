<?php

namespace App\Modules\WorkOrders\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Rbac\PermissionChecker;
use App\Modules\Tenancy\Idempotency\IdempotencyKeyHeader;
use App\Modules\WorkOrders\Actions\CreateWorkOrder;
use App\Modules\WorkOrders\Actions\UpdateWorkOrder;
use App\Modules\WorkOrders\Http\Requests\CreateWorkOrderRequest;
use App\Modules\WorkOrders\Http\Requests\ListWorkOrdersRequest;
use App\Modules\WorkOrders\Http\Requests\UpdateWorkOrderRequest;
use App\Modules\WorkOrders\Http\Resources\WorkOrderPresenter;
use App\Modules\WorkOrders\Queries\WorkOrderListing;
use App\Modules\WorkOrders\Queries\WorkOrderLookup;
use App\Support\Http\Listing\PagedResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class WorkOrderController extends Controller
{
    public function index(ListWorkOrdersRequest $request, WorkOrderListing $listing, PermissionChecker $permissions): JsonResponse
    {
        $actor = $this->actor($request);
        $page = $request->pageQuery();
        $presenter = WorkOrderPresenter::for($actor, $permissions);

        return PagedResponse::make($listing->filtered($request->orderFilters(), $page, $actor), $page, fn ($order): array => $presenter->summary($order), $request);
    }

    public function store(CreateWorkOrderRequest $request, CreateWorkOrder $create): JsonResponse
    {
        $outcome = $create->handle($this->actor($request), $request->validated(), (string) IdempotencyKeyHeader::from($request, required: true));

        $response = response()->json($outcome->body, $outcome->status)
            ->header('Location', '/api/v1/work-orders/'.$outcome->body['data']['id']);

        return $outcome->replayed ? $response->header('Idempotency-Replayed', 'true') : $response;
    }

    public function show(Request $request, string $workOrderId, WorkOrderLookup $orders, PermissionChecker $permissions): JsonResponse
    {
        $actor = $this->actor($request);
        $order = $orders->find($workOrderId, $actor);
        Gate::forUser($actor)->authorize('view', $order);

        return response()->json(['data' => WorkOrderPresenter::for($actor, $permissions)->detail($order)]);
    }

    /**
     * The route asks for `work_orders.update`, so the Technician is a 403 whatever the order, before any order is looked up: the same answer
     * for his own order, for the order of another and for an id that does not exist, which tells him nothing (reconciliation-log).
     * The policy below is the second barrier: the order has to be one the user sees, and he has to be allowed to change it.
     */
    public function update(UpdateWorkOrderRequest $request, string $workOrderId, WorkOrderLookup $orders, UpdateWorkOrder $update, PermissionChecker $permissions): JsonResponse
    {
        $actor = $this->actor($request);
        Gate::forUser($actor)->authorize('update', $orders->find($workOrderId, $actor));

        return response()->json(['data' => WorkOrderPresenter::for($actor, $permissions)->detail($update->handle($actor, $workOrderId, $request->validated()))]);
    }

    private function actor(Request $request): User
    {
        $user = $request->user();
        assert($user instanceof User);

        return $user;
    }
}
