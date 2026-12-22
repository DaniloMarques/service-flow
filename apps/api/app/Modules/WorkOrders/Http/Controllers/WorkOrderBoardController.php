<?php

namespace App\Modules\WorkOrders\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Rbac\PermissionChecker;
use App\Modules\WorkOrders\Http\Requests\BoardColumnRequest;
use App\Modules\WorkOrders\Http\Requests\BoardRequest;
use App\Modules\WorkOrders\Http\Resources\WorkOrderPresenter;
use App\Modules\WorkOrders\Queries\WorkOrderBoard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** The read-only board (SCR-09): the Technician, who does not see all the orders, is a 403 here (he uses `GET /work-orders?view=active`). */
class WorkOrderBoardController extends Controller
{
    public function board(BoardRequest $request, WorkOrderBoard $board, PermissionChecker $permissions): JsonResponse
    {
        $actor = $this->actor($request);
        Gate::forUser($actor)->authorize('view-work-order-board');
        $presenter = WorkOrderPresenter::for($actor, $permissions);

        $columns = array_map(fn (array $column): array => [
            'status' => $column['status'],
            'total' => $column['total'],
            'items' => $column['rows']->map(fn ($order): array => $presenter->summary($order))->all(),
            'next_cursor' => $column['next_cursor'],
        ], $board->columns($request->boardFilters(), $request->limit(), $request->includeClosed(), $actor));

        return response()->json(['data' => ['columns' => $columns]]);
    }

    public function column(BoardColumnRequest $request, string $status, WorkOrderBoard $board, PermissionChecker $permissions): JsonResponse
    {
        $actor = $this->actor($request);
        Gate::forUser($actor)->authorize('view-work-order-board');
        $presenter = WorkOrderPresenter::for($actor, $permissions);
        $page = $board->more($request->status(), $request->boardFilters(), $request->cursorQuery(), $actor);

        return response()->json([
            'data' => $page['rows']->map(fn ($order): array => $presenter->summary($order))->all(),
            'meta' => ['limit' => $request->cursorQuery()->limit, 'has_more' => $page['has_more'], 'next_cursor' => $page['next_cursor'], 'prev_cursor' => null, 'total' => $page['total']],
        ]);
    }

    private function actor(Request $request): User
    {
        $user = $request->user();
        assert($user instanceof User);

        return $user;
    }
}
