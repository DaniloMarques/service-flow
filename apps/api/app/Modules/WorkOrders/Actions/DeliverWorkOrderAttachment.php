<?php

namespace App\Modules\WorkOrders\Actions;

use App\Modules\Files\Delivery\AttachmentDelivery;
use App\Modules\Files\Storage\ObjectSeal;
use App\Modules\Identity\Models\User;
use App\Modules\WorkOrders\Queries\WorkOrderAttachments;
use App\Modules\WorkOrders\Support\OrderAttachments;
use App\Support\Http\ProblemException;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

/**
 * The authorized read of an attachment (US-WO-29, US-SEC-04): asked at EVERY request, never remembered. The order must be one the
 * user sees (the Technician: only his own, 404 for the others), the attachment must be inside THAT order (another order of the same company is a 404)
 * and `available` (pending, rejected and removed are the same 404), and the object in the storage must still be the one that was verified (the ETag the
 * verification kept, `ObjectSeal`): a file written over it with the presigned PUT after the check is not delivered, and the refusal is logged without
 * the key. Only then `AttachmentDelivery` answers with the redirect that the proxy turns into the bytes (nosniff, type and disposition from the
 * database, no store), so nothing about the file ever passes through PHP.
 */
final class DeliverWorkOrderAttachment
{
    public function __construct(
        private readonly WorkOrderAttachments $attachments,
        private readonly ObjectSeal $seal,
        private readonly AttachmentDelivery $delivery,
    ) {}

    /** @throws ProblemException 404 */
    public function handle(User $actor, string $workOrderId, string $attachmentId): Response
    {
        [$order, $attachment] = $this->attachments->find($actor, $workOrderId, $attachmentId);
        Gate::forUser($actor)->authorize('view', $order);

        if ($attachment->status !== 'available') {
            throw new ProblemException('not_found');
        }
        if (! $this->seal->intact($attachment->storage_key, $attachment->verified_etag)) {
            throw new ProblemException('not_found');
        }

        return $this->delivery->response(OrderAttachments::record($attachment));
    }
}
