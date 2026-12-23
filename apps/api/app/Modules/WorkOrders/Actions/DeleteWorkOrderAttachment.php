<?php

namespace App\Modules\WorkOrders\Actions;

use App\Modules\Audit\Actions\RecordAuditEvent;
use App\Modules\Files\Storage\ObjectStore;
use App\Modules\Files\Storage\StorageKey;
use App\Modules\Identity\Models\User;
use App\Modules\Tenancy\TenantContext;
use App\Modules\WorkOrders\Models\WorkOrderAttachment;
use App\Modules\WorkOrders\Queries\WorkOrderAttachments;
use App\Modules\WorkOrders\Support\OrderLocks;
use App\Modules\WorkOrders\Support\StateGuard;
use App\Modules\WorkOrders\Support\WorkOrderStatuses;
use App\Support\Http\ProblemException;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Removes an attachment (US-WO-30, BR-WO-43): the row is soft deleted (`deleted_at`, `deleted_by`, the event `attachment_removed` with the id, no
 * name) and, once that is committed, the OBJECT is deleted from the storage and the row says so (`object_removed_at`). If the storage call fails the row
 * stays removed and the cleanup job finishes the work (it looks for removed rows whose object is not gone yet): the user never waits for it and
 * never sees the file again. Who may: the author (`work_orders.attach`) or whoever holds `work_orders.update` (the Policy, asked by the controller before the state and again here on the locked row); a closed or cancelled
 * order is `work_order_locked`.
 */
final class DeleteWorkOrderAttachment
{
    public function __construct(
        private readonly OrderLocks $locks,
        private readonly StateGuard $guard,
        private readonly WorkOrderAttachments $attachments,
        private readonly RecordAuditEvent $audit,
        private readonly ObjectStore $store,
        private readonly StorageKey $keys,
        private readonly TenantContext $tenant,
    ) {}

    /** @throws ProblemException 403, 404, 409 `work_order_locked` */
    public function handle(User $actor, string $workOrderId, string $attachmentId): void
    {
        $key = DB::transaction(function () use ($actor, $workOrderId, $attachmentId): string {
            $order = $this->locks->lock($workOrderId, $actor);
            $this->guard->inStatus($order, $actor, 'attach', WorkOrderStatuses::WRITABLE, null);

            $attachment = $this->attachments->lock((string) $order->getKey(), $attachmentId);
            // The controller asked the Policy before: the second look is on the locked row, so the author is the one that is in the database NOW
            if (! Gate::forUser($actor)->allows('removeAttachment', [$order, $attachment])) {
                throw new ProblemException('forbidden');
            }

            $attachment->forceFill(['deleted_at' => CarbonImmutable::now(), 'deleted_by' => $actor->getKey()])->save();
            $this->audit->handle('work_order.attachment_removed', (string) $order->getKey(), [
                'attachment_id' => ['old' => $attachment->getKey(), 'new' => null],
            ]);

            return $attachment->storage_key;
        });

        $this->removeObject($attachmentId, $key);
    }

    /** After the commit; a failure is for the cleanup to finish, not for the user. */
    private function removeObject(string $attachmentId, string $key): void
    {
        try {
            $this->keys->assertOwned($key);
            $this->store->delete($key);
            WorkOrderAttachment::query()->whereKey($attachmentId)->update(['object_removed_at' => CarbonImmutable::now()]);
        } catch (Throwable $e) {
            Log::warning('files.attachment.object_removal_failed', ['company_id' => $this->tenant->id(), 'attachment_id' => $attachmentId, 'exception' => $e::class]);
        }
    }
}
