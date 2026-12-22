<?php

namespace App\Modules\WorkOrders\Queries;

use App\Modules\Identity\Models\User;
use App\Modules\WorkOrders\Models\WorkOrder;
use App\Modules\WorkOrders\Models\WorkOrderAttachment;
use App\Support\Http\ProblemException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * The attachments of an order the user sees. The order is found through the visibility of the user first (404), and an attachment is only ever found
 * INSIDE that order: the id of an attachment of another order of the same company is a 404, like one that does not exist or was removed (BR-WO-43). The
 * name of the person who sent it comes with the row. The key of the object and its ETag are columns of the row that no presenter reads.
 */
final class WorkOrderAttachments
{
    public function __construct(private readonly WorkOrderLookup $orders) {}

    /** @return Builder<WorkOrderAttachment> */
    private function rows(): Builder
    {
        return WorkOrderAttachment::query()
            ->join('users as uploader', 'uploader.id', '=', 'work_order_attachments.uploaded_by')
            ->whereNull('work_order_attachments.deleted_at')
            ->select('work_order_attachments.*', 'uploader.name as uploader_name');
    }

    /** @return Collection<int, WorkOrderAttachment> the attachments that were not removed, oldest first (at most 30, BR-WO-42) */
    public function list(User $actor, string $workOrderId): Collection
    {
        $order = $this->orders->find($workOrderId, $actor);

        return $this->rows()->where('work_order_attachments.work_order_id', $order->getKey())
            ->orderBy('work_order_attachments.created_at')->orderBy('work_order_attachments.id')->get();
    }

    /**
     * @return array{0: WorkOrder, 1: WorkOrderAttachment}
     *
     * @throws ProblemException 404
     */
    public function find(User $actor, string $workOrderId, string $attachmentId): array
    {
        $order = $this->orders->find($workOrderId, $actor);

        return [$order, $this->inOrder($order, $attachmentId)];
    }

    /** @throws ProblemException 404 when the id is malformed, unknown, removed or of another order */
    public function inOrder(WorkOrder $order, string $attachmentId): WorkOrderAttachment
    {
        if (! Str::isUuid($attachmentId)) {
            throw new ProblemException('not_found');
        }

        return $this->rows()->where('work_order_attachments.id', $attachmentId)->where('work_order_attachments.work_order_id', $order->getKey())->first()
            ?? throw new ProblemException('not_found');
    }

    /**
     * The row of the attachment, locked, inside the transaction of an action that has the order locked (and so the two locks come in the same order).
     *
     * @throws ProblemException 404
     */
    public function lock(string $workOrderId, string $attachmentId): WorkOrderAttachment
    {
        if (! Str::isUuid($attachmentId)) {
            throw new ProblemException('not_found');
        }

        return WorkOrderAttachment::query()->whereKey($attachmentId)->where('work_order_id', $workOrderId)->whereNull('deleted_at')->lockForUpdate()->first()
            ?? throw new ProblemException('not_found');
    }

    /** The row as the answer shows it (with the name of who sent it), after a change. */
    public function one(string $attachmentId): WorkOrderAttachment
    {
        return $this->rows()->where('work_order_attachments.id', $attachmentId)->firstOrFail();
    }
}
