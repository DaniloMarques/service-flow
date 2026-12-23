<?php

namespace App\Modules\WorkOrders\Actions;

use App\Modules\Files\Jobs\VerifyAttachment;
use App\Modules\Identity\Models\User;
use App\Modules\Tenancy\TenantContext;
use App\Modules\WorkOrders\Models\WorkOrderAttachment;
use App\Modules\WorkOrders\Queries\WorkOrderAttachments;
use App\Modules\WorkOrders\Support\OrderLocks;
use App\Modules\WorkOrders\Support\StateGuard;
use App\Modules\WorkOrders\Support\WorkOrderStatuses;
use App\Support\Http\ProblemException;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Step 3 of the upload (BR-WO-42, US-WO-27, US-SEC-10): the browser says it sent the file. The API does not touch the storage here: it marks
 * `confirmed_at` and queues `VerifyAttachment` after the commit, which reads the OBJECT (size, type, bytes, ETag) and decides. Only the person who
 * created the attachment confirms it (403 for anyone else), once: a second confirmation, of an attachment that is confirmed, available or rejected,
 * is `attachment_not_pending` and queues nothing, so a repeated click cannot start a second verification. An order that was closed or cancelled
 * meanwhile is `work_order_locked`.
 */
final class ConfirmWorkOrderAttachment
{
    public function __construct(
        private readonly OrderLocks $locks,
        private readonly StateGuard $guard,
        private readonly WorkOrderAttachments $attachments,
        private readonly TenantContext $tenant,
        private readonly Request $request,
    ) {}

    /**
     * @throws ProblemException 403 (not the author), 404, 409 `work_order_locked` or `attachment_not_pending`
     */
    public function handle(User $actor, string $workOrderId, string $attachmentId): WorkOrderAttachment
    {
        DB::transaction(function () use ($actor, $workOrderId, $attachmentId): void {
            $order = $this->locks->lock($workOrderId, $actor);
            $this->guard->inStatus($order, $actor, 'attach', WorkOrderStatuses::WRITABLE, null);

            $attachment = $this->attachments->lock((string) $order->getKey(), $attachmentId);
            if ($attachment->uploaded_by !== (string) $actor->getKey()) {
                throw new ProblemException('forbidden');
            }
            if ($attachment->status !== 'pending' || $attachment->confirmed_at !== null) {
                throw new ProblemException('attachment_not_pending');
            }

            $attachment->forceFill(['confirmed_at' => CarbonImmutable::now()])->save();

            $requestId = $this->request->attributes->get('request_id');
            // `afterCommit`: the job is released only when this transaction commits, and never if it rolls back
            dispatch(new VerifyAttachment($this->tenant->id(), (string) $attachment->getKey(), is_string($requestId) ? $requestId : null));
        });

        return $this->attachments->one($attachmentId);
    }
}
