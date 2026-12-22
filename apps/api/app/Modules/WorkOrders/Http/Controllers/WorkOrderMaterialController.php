<?php

namespace App\Modules\WorkOrders\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Rbac\PermissionChecker;
use App\Modules\WorkOrders\Actions\SaveWorkOrderMaterial;
use App\Modules\WorkOrders\Http\Requests\CreateMaterialRequest;
use App\Modules\WorkOrders\Http\Requests\ListMaterialsRequest;
use App\Modules\WorkOrders\Http\Requests\UpdateMaterialRequest;
use App\Modules\WorkOrders\Http\Resources\OrderCardPresenters;
use App\Modules\WorkOrders\Queries\WorkOrderLookup;
use App\Modules\WorkOrders\Queries\WorkOrderMaterials;
use App\Support\Http\Listing\PagedResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/**
 * The materials of an order (US-WO-31, BR-WO-44): list, register, edit and remove. The cost is left out of the answer, by the presenter,
 * for whoever has no `finance.view`. 404 (the order or the material is not visible), then 403 (the Policy, or the cost field), then the 409s and the 422s
 * of the Action.
 */
class WorkOrderMaterialController extends Controller
{
    public function index(ListMaterialsRequest $request, string $workOrderId, WorkOrderMaterials $materials, PermissionChecker $permissions): JsonResponse
    {
        $actor = $this->actor($request);
        $page = $request->pageQuery();
        $presenter = OrderCardPresenters::for($actor, $permissions);

        return PagedResponse::make($materials->forOrder($actor, $workOrderId, $page), $page, fn ($material): array => $presenter->material($material), $request);
    }

    public function store(CreateMaterialRequest $request, string $workOrderId, WorkOrderLookup $orders, SaveWorkOrderMaterial $save, PermissionChecker $permissions): JsonResponse
    {
        $actor = $this->actor($request);
        Gate::forUser($actor)->authorize('materials', $orders->find($workOrderId, $actor));
        $material = $save->create($actor, $workOrderId, $request->validated());

        return response()->json(['data' => OrderCardPresenters::for($actor, $permissions)->material($material)], 201)
            ->header('Location', '/api/v1/work-orders/'.$workOrderId.'/materials/'.$material->getKey());
    }

    public function update(UpdateMaterialRequest $request, string $workOrderId, string $materialId, WorkOrderLookup $orders, WorkOrderMaterials $materials, SaveWorkOrderMaterial $save, PermissionChecker $permissions): JsonResponse
    {
        $actor = $this->actor($request);
        $order = $orders->find($workOrderId, $actor);
        $materials->inOrder($order, $materialId);
        Gate::forUser($actor)->authorize('materials', $order);

        return response()->json(['data' => OrderCardPresenters::for($actor, $permissions)->material($save->edit($actor, $workOrderId, $materialId, $request->validated()))]);
    }

    public function destroy(Request $request, string $workOrderId, string $materialId, WorkOrderLookup $orders, WorkOrderMaterials $materials, SaveWorkOrderMaterial $save): Response
    {
        $actor = $this->actor($request);
        $order = $orders->find($workOrderId, $actor);
        $materials->inOrder($order, $materialId);
        Gate::forUser($actor)->authorize('materials', $order);
        $save->remove($actor, $workOrderId, $materialId);

        return response()->noContent();
    }

    private function actor(Request $request): User
    {
        $user = $request->user();
        assert($user instanceof User);

        return $user;
    }
}
