<?php

namespace App\Modules\WorkOrders\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Rbac\PermissionChecker;
use App\Modules\WorkOrders\Actions\CreateWorkOrderComment;
use App\Modules\WorkOrders\Http\Requests\CreateCommentRequest;
use App\Modules\WorkOrders\Http\Requests\ListCommentsRequest;
use App\Modules\WorkOrders\Http\Resources\OrderCardPresenters;
use App\Modules\WorkOrders\Queries\WorkOrderComments;
use App\Modules\WorkOrders\Queries\WorkOrderLookup;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** `GET` and `POST /work-orders/{id}/comments` (listWorkOrderComments, createWorkOrderComment, US-WO-25): append-only, oldest first, by cursor. */
class WorkOrderCommentController extends Controller
{
    public function index(ListCommentsRequest $request, string $workOrderId, WorkOrderComments $comments, PermissionChecker $permissions): JsonResponse
    {
        $actor = $this->actor($request);
        $page = $request->cursorQuery();
        $slice = $comments->page($actor, $workOrderId, $page);
        $presenter = OrderCardPresenters::for($actor, $permissions);

        return response()->json([
            'data' => $slice['rows']->map(fn ($comment): array => $presenter->comment($comment))->all(),
            'meta' => ['limit' => $page->limit, 'has_more' => $slice['has_more'], 'next_cursor' => $slice['next_cursor'], 'prev_cursor' => null],
        ]);
    }

    public function store(CreateCommentRequest $request, string $workOrderId, WorkOrderLookup $orders, CreateWorkOrderComment $create, PermissionChecker $permissions): JsonResponse
    {
        $actor = $this->actor($request);
        Gate::forUser($actor)->authorize('comment', $orders->find($workOrderId, $actor));
        $comment = $create->handle($actor, $workOrderId, $request->validated());

        return response()->json(['data' => OrderCardPresenters::for($actor, $permissions)->comment($comment)], 201)
            ->header('Location', '/api/v1/work-orders/'.$workOrderId.'/comments');
    }

    private function actor(Request $request): User
    {
        $user = $request->user();
        assert($user instanceof User);

        return $user;
    }
}
