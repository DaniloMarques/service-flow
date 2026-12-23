<?php

namespace App\Modules\WorkOrders\Actions;

use App\Modules\Files\Storage\ObjectStore;
use App\Modules\Files\Storage\SignedUpload;
use App\Modules\Files\Storage\StorageKey;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Rbac\PermissionChecker;
use App\Modules\Tenancy\Idempotency\IdempotentResponse;
use App\Modules\Tenancy\Idempotency\RequestFingerprint;
use App\Modules\Tenancy\Idempotency\RunIdempotently;
use App\Modules\WorkOrders\Models\WorkOrderAttachment;
use App\Modules\WorkOrders\Queries\WorkOrderAttachments;
use App\Modules\WorkOrders\Support\OrderLocks;
use App\Modules\WorkOrders\Support\StateGuard;
use App\Modules\WorkOrders\Support\WorkOrderStatuses;
use App\Support\Http\ProblemException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Step 1 of the upload (BR-WO-42, sequences.md 3.1): it records the attachment as `pending` and signs the PUT that the browser will send
 * straight to the storage. The order is locked while the row is written, so the limit of 30 (not removed) cannot be passed by two requests at once and
 * an order that was just closed takes no attachment (`work_order_locked`). The key of the object is built from ids by `StorageKey`; the name of the file
 * is for display only. The signed URL promises the declared type and size (a PUT that differs is refused by the storage) and lives 10 minutes.
 *
 * The `Idempotency-Key` is optional here: with it, a repeat gives back the SAME attachment and no second `pending` row. What the key keeps for 24 hours
 * is the attachment without the URL: the URL is a capability (a bearer of 10 minutes), so it is signed again on every answer, only while the
 * attachment is still waiting for its file; a repeat after that is `attachment_not_pending`.
 */
final class CreateWorkOrderAttachment
{
    /** BR-WO-42: attachments that were not removed, per order. */
    public const LIMIT = 30;

    public function __construct(
        private readonly OrderLocks $locks,
        private readonly StateGuard $guard,
        private readonly PermissionChecker $permissions,
        private readonly RunIdempotently $idempotently,
        private readonly StorageKey $keys,
        private readonly ObjectStore $store,
        private readonly WorkOrderAttachments $attachments,
    ) {}

    /**
     * @param  array<string, mixed>  $data  the validated body
     * @return array{attachment: WorkOrderAttachment, upload: SignedUpload, replayed: bool}
     *
     * @throws ProblemException 403 `field_forbidden`, 404, 409 `work_order_locked` or `attachment_not_pending` (a repeat of a finished one)
     * @throws ValidationException 422 on `filename` when the order has 30
     */
    public function handle(User $actor, string $workOrderId, array $data, ?string $idempotencyKey): array
    {
        $visibility = (string) ($data['visibility'] ?? 'internal');
        if ($visibility === 'customer' && ! $this->permissions->allows($actor, 'work_orders.comment_public')) {
            throw new ProblemException('field_forbidden', ['field' => 'visibility']);
        }

        // The order is part of what was asked: the same key on another order is another request, not a repeat
        $outcome = $this->idempotently->handle(
            'createWorkOrderAttachment',
            $idempotencyKey,
            RequestFingerprint::of(['work_order_id' => strtolower($workOrderId), 'filename' => $data['filename'], 'content_type' => $data['content_type'], 'size_bytes' => $data['size_bytes'], 'visibility' => $visibility]),
            fn (): IdempotentResponse => $this->create($actor, $workOrderId, $data, $visibility),
        );

        $attachment = $this->attachments->one((string) $outcome->body['data']['attachment']['id']);
        if ($attachment->stage() !== 'uploading') {
            throw new ProblemException('attachment_not_pending');
        }

        return [
            'attachment' => $attachment,
            'upload' => $this->store->presignPut($attachment->storage_key, $attachment->content_type, (int) $attachment->declared_size_bytes),
            'replayed' => $outcome->replayed,
        ];
    }

    /** @param  array<string, mixed>  $data */
    private function create(User $actor, string $workOrderId, array $data, string $visibility): IdempotentResponse
    {
        $order = $this->locks->lock($workOrderId, $actor);
        $this->guard->inStatus($order, $actor, 'attach', WorkOrderStatuses::WRITABLE, null);

        if (WorkOrderAttachment::query()->where('work_order_id', $order->getKey())->whereNull('deleted_at')->count() >= self::LIMIT) {
            throw ValidationException::withMessages(['filename' => ['limit_reached']]);
        }

        $id = (string) Str::uuid7();
        $attachment = WorkOrderAttachment::query()->forceCreate([
            'id' => $id,
            'work_order_id' => $order->getKey(),
            'uploaded_by' => $actor->getKey(),
            'original_filename' => (string) $data['filename'],
            'content_type' => (string) $data['content_type'],
            'declared_size_bytes' => (int) $data['size_bytes'],
            'storage_key' => $this->keys->attachment((string) $order->getKey(), $id),
            'visibility' => $visibility,
        ]);

        // What is kept for 24 hours: the id, so a repeat finds the same row. Nothing the user could not read again.
        return new IdempotentResponse(201, ['data' => ['attachment' => ['id' => (string) $attachment->getKey()]]], 'work_order_attachment', $id);
    }
}
