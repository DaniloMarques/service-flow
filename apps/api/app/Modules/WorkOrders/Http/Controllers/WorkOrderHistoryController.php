<?php

namespace App\Modules\WorkOrders\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Rbac\PermissionChecker;
use App\Modules\WorkOrders\Http\Requests\WorkOrderHistoryRequest;
use App\Modules\WorkOrders\Http\Resources\TimelinePresenter;
use App\Modules\WorkOrders\Queries\WorkOrderTimeline;
use Illuminate\Http\JsonResponse;

/** `GET /work-orders/{id}/history` (listWorkOrderHistory, US-WO-33): the timeline of an order the user sees, newest first, by cursor. */
class WorkOrderHistoryController extends Controller
{
    public function index(WorkOrderHistoryRequest $request, string $workOrderId, WorkOrderTimeline $timeline, PermissionChecker $permissions): JsonResponse
    {
        $actor = $request->user();
        assert($actor instanceof User);
        $page = $request->cursorQuery();
        $slice = $timeline->page($actor, $workOrderId, $page);
        $presenter = TimelinePresenter::for($actor, $permissions, $timeline->technicianNames($slice['rows']));

        return response()->json([
            'data' => $slice['rows']->map(fn ($row): array => $presenter->entry($row))->all(),
            'meta' => ['limit' => $page->limit, 'has_more' => $slice['has_more'], 'next_cursor' => $slice['next_cursor'], 'prev_cursor' => null],
        ]);
    }
}
