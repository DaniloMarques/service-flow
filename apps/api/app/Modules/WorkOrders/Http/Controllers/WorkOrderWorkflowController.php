<?php

namespace App\Modules\WorkOrders\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Rbac\PermissionChecker;
use App\Modules\WorkOrders\Actions\ReassignWorkOrder;
use App\Modules\WorkOrders\Actions\RescheduleWorkOrder;
use App\Modules\WorkOrders\Actions\TransitionWorkOrder;
use App\Modules\WorkOrders\Actions\UpdateWorkOrderResult;
use App\Modules\WorkOrders\Http\Requests\ReassignWorkOrderRequest;
use App\Modules\WorkOrders\Http\Requests\RescheduleWorkOrderRequest;
use App\Modules\WorkOrders\Http\Requests\TransitionWorkOrderRequest;
use App\Modules\WorkOrders\Http\Requests\UpdateWorkOrderResultRequest;
use App\Modules\WorkOrders\Http\Resources\WorkOrderPresenter;
use App\Modules\WorkOrders\Queries\WorkOrderLookup;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/**
 * The workflow of an order: the transitions (T01 to T18), the reassignment (E01), the new date of a visit (E02) and the result (E04). Each answers
 * with the order as the user reads it, with the `allowed_actions` of the new state. The order of the answers is the one of the contract
 * (auth-authz.md 11): 404 (the order is not one the user sees, `WorkOrderLookup`), then 403 (the permission of the action, the Policy), then the 409s
 * of the state and the 422s of the fields, which the Action decides on the locked row. The form request before this only checks the shape.
 */
class WorkOrderWorkflowController extends Controller
{
    /**
     * Not behind a route permission: each action has its own (`Workflow::routePermission`), and the Technician reaches `start`, `pause`, `resume`
     * and `complete` in his own orders. Technician and order of another: 404; Technician and a permission he does not hold: 403.
     */
    public function transition(TransitionWorkOrderRequest $request, string $workOrderId, WorkOrderLookup $orders, TransitionWorkOrder $transition, PermissionChecker $permissions): JsonResponse
    {
        $actor = $this->actor($request);
        $order = $orders->find($workOrderId, $actor);
        $action = (string) $request->validated('action');
        Gate::forUser($actor)->authorize('transition', [$order, $action]);

        return response()->json(['data' => WorkOrderPresenter::for($actor, $permissions)->detail($transition->handle($actor, $workOrderId, $action, $request->validated()))]);
    }

    public function reassign(ReassignWorkOrderRequest $request, string $workOrderId, WorkOrderLookup $orders, ReassignWorkOrder $reassign, PermissionChecker $permissions): JsonResponse
    {
        $actor = $this->actor($request);
        Gate::forUser($actor)->authorize('reassign', $orders->find($workOrderId, $actor));

        return response()->json(['data' => WorkOrderPresenter::for($actor, $permissions)->detail($reassign->handle($actor, $workOrderId, $request->validated()))]);
    }

    public function reschedule(RescheduleWorkOrderRequest $request, string $workOrderId, WorkOrderLookup $orders, RescheduleWorkOrder $reschedule, PermissionChecker $permissions): JsonResponse
    {
        $actor = $this->actor($request);
        Gate::forUser($actor)->authorize('reschedule', $orders->find($workOrderId, $actor));

        return response()->json(['data' => WorkOrderPresenter::for($actor, $permissions)->detail($reschedule->handle($actor, $workOrderId, $request->validated()))]);
    }

    public function result(UpdateWorkOrderResultRequest $request, string $workOrderId, WorkOrderLookup $orders, UpdateWorkOrderResult $result, PermissionChecker $permissions): JsonResponse
    {
        $actor = $this->actor($request);
        Gate::forUser($actor)->authorize('updateResult', $orders->find($workOrderId, $actor));

        return response()->json(['data' => WorkOrderPresenter::for($actor, $permissions)->detail($result->handle($actor, $workOrderId, $request->validated()))]);
    }

    private function actor(Request $request): User
    {
        $user = $request->user();
        assert($user instanceof User);

        return $user;
    }
}
