<?php

namespace App\Modules\WorkOrders\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Rbac\PermissionChecker;
use App\Modules\Tenancy\Idempotency\IdempotencyKeyHeader;
use App\Modules\WorkOrders\Actions\ConfirmWorkOrderAttachment;
use App\Modules\WorkOrders\Actions\CreateWorkOrderAttachment;
use App\Modules\WorkOrders\Actions\DeleteWorkOrderAttachment;
use App\Modules\WorkOrders\Actions\DeliverWorkOrderAttachment;
use App\Modules\WorkOrders\Http\Requests\CreateAttachmentRequest;
use App\Modules\WorkOrders\Http\Resources\OrderCardPresenters;
use App\Modules\WorkOrders\Queries\WorkOrderAttachments;
use App\Modules\WorkOrders\Queries\WorkOrderLookup;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/**
 * The attachments of an order (US-WO-27 to 30, BR-WO-42, BR-WO-43): the list and the one of them (the state of the verification), the three steps
 * of the upload (the URL, the PUT that the browser sends to the storage, the confirmation), the delivery and the removal. The order of the answers is
 * the one of the contract: 404 (the order is not one the user sees, or the attachment is not in it), 403 (the Policy), then the 409s and 422s that the
 * Action decides on the locked row.
 */
class WorkOrderAttachmentController extends Controller
{
    private const MAX_PAGE = 100;

    public function index(Request $request, string $workOrderId, WorkOrderAttachments $attachments, PermissionChecker $permissions): JsonResponse
    {
        $actor = $this->actor($request);
        $presenter = OrderCardPresenters::for($actor, $permissions);
        $items = $attachments->list($actor, $workOrderId)->map(fn ($attachment): array => $presenter->attachment($attachment))->values();
        $path = '/api/v1/work-orders/'.$workOrderId.'/attachments?page=1';

        // A bounded collection (30 at most, BR-WO-42): one page, in the envelope of the lists
        return response()->json([
            'data' => $items->all(),
            'meta' => ['page' => 1, 'per_page' => self::MAX_PAGE, 'total' => $items->count(), 'last_page' => 1, 'from' => $items->isEmpty() ? null : 1, 'to' => $items->isEmpty() ? null : $items->count()],
            'links' => ['first' => $path, 'last' => $path, 'prev' => null, 'next' => null],
        ]);
    }

    public function show(Request $request, string $workOrderId, string $attachmentId, WorkOrderAttachments $attachments, PermissionChecker $permissions): JsonResponse
    {
        $actor = $this->actor($request);
        [$order, $attachment] = $attachments->find($actor, $workOrderId, $attachmentId);
        Gate::forUser($actor)->authorize('view', $order);

        return response()->json(['data' => OrderCardPresenters::for($actor, $permissions)->attachment($attachment)]);
    }

    public function store(CreateAttachmentRequest $request, string $workOrderId, WorkOrderLookup $orders, CreateWorkOrderAttachment $create, PermissionChecker $permissions): JsonResponse
    {
        $actor = $this->actor($request);
        Gate::forUser($actor)->authorize('attach', $orders->find($workOrderId, $actor));
        $result = $create->handle($actor, $workOrderId, $request->validated(), IdempotencyKeyHeader::from($request, required: false));
        $upload = $result['upload'];

        $response = response()->json(['data' => [
            'attachment' => OrderCardPresenters::for($actor, $permissions)->attachment($result['attachment']),
            'upload' => [
                'method' => 'PUT',
                'url' => $upload->url,
                'headers' => [...$upload->headers(), 'Content-Length' => (string) $upload->contentLength],
                'expires_at' => $upload->expiresAt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
                'max_size_bytes' => $upload->contentLength,
            ],
        ]], 201)->header('Location', '/api/v1/work-orders/'.$workOrderId.'/attachments/'.$result['attachment']->getKey());

        return $result['replayed'] ? $response->header('Idempotency-Replayed', 'true') : $response;
    }

    public function confirm(Request $request, string $workOrderId, string $attachmentId, WorkOrderAttachments $attachments, ConfirmWorkOrderAttachment $confirm, PermissionChecker $permissions): JsonResponse
    {
        $actor = $this->actor($request);
        [$order, $attachment] = $attachments->find($actor, $workOrderId, $attachmentId);
        Gate::forUser($actor)->authorize('confirmAttachment', [$order, $attachment]);

        return response()->json(['data' => OrderCardPresenters::for($actor, $permissions)->attachment($confirm->handle($actor, $workOrderId, $attachmentId))], 202);
    }

    public function content(Request $request, string $workOrderId, string $attachmentId, DeliverWorkOrderAttachment $deliver): Response
    {
        return $deliver->handle($this->actor($request), $workOrderId, $attachmentId);
    }

    public function destroy(Request $request, string $workOrderId, string $attachmentId, WorkOrderAttachments $attachments, DeleteWorkOrderAttachment $delete): Response
    {
        $actor = $this->actor($request);
        [$order, $attachment] = $attachments->find($actor, $workOrderId, $attachmentId);
        Gate::forUser($actor)->authorize('removeAttachment', [$order, $attachment]);
        $delete->handle($actor, $workOrderId, $attachmentId);

        return response()->noContent();
    }

    private function actor(Request $request): User
    {
        $user = $request->user();
        assert($user instanceof User);

        return $user;
    }
}
