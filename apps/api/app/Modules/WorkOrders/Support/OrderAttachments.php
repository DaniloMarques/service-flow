<?php

namespace App\Modules\WorkOrders\Support;

use App\Modules\Audit\Actions\RecordAuditEvent;
use App\Modules\Files\Attachments\AttachmentRecord;
use App\Modules\Files\Attachments\AttachmentRepository;
use App\Modules\Files\Attachments\RejectionReason;
use App\Modules\WorkOrders\Models\WorkOrderAttachment;
use Illuminate\Support\Facades\DB;

/**
 * The port of the Files module over `work_order_attachments` (the verification, `VerifyAttachment`, reads and decides through it). Every method
 * runs inside the tenant context of the job, so the tenant scope and row level security decide what is visible: a row of another company is simply
 * absent. The decisions are conditional on the row still being `pending` and not removed, so a repeated or late job changes nothing (BR-SEC-08,
 * US-SEC-10). The event `attachment_added` is written in the same transaction as the change to `available`, in the name of the person who sent the file.
 */
final class OrderAttachments implements AttachmentRepository
{
    public function __construct(private readonly RecordAuditEvent $audit) {}

    public function find(string $id): ?AttachmentRecord
    {
        $row = WorkOrderAttachment::query()->whereKey($id)->first();

        return $row === null ? null : self::record($row);
    }

    public function markAvailable(string $id, int $verifiedSizeBytes, string $etag): bool
    {
        return DB::transaction(function () use ($id, $verifiedSizeBytes, $etag): bool {
            $changed = WorkOrderAttachment::query()->whereKey($id)->where('status', 'pending')->whereNull('deleted_at')->whereNotNull('confirmed_at')
                ->update(['status' => 'available', 'verified_size_bytes' => $verifiedSizeBytes, 'verified_etag' => $etag]);
            if ($changed !== 1) {
                return false;
            }

            $row = WorkOrderAttachment::query()->whereKey($id)->firstOrFail();
            $this->audit->handle('work_order.attachment_added', $row->work_order_id, [
                'attachment_id' => ['old' => null, 'new' => $row->getKey()],
                'content_type' => ['old' => null, 'new' => $row->content_type],
                'size_bytes' => ['old' => null, 'new' => $verifiedSizeBytes],
            ], actorUserId: $row->uploaded_by);

            return true;
        });
    }

    public function markRejected(string $id, RejectionReason $reason): bool
    {
        return WorkOrderAttachment::query()->whereKey($id)->where('status', 'pending')->whereNull('deleted_at')
            ->update(['status' => 'rejected', 'rejection_reason' => $reason->value]) === 1;
    }

    public static function record(WorkOrderAttachment $row): AttachmentRecord
    {
        return new AttachmentRecord(
            id: (string) $row->getKey(),
            companyId: (string) $row->getAttribute('company_id'),
            storageKey: $row->storage_key,
            contentType: $row->content_type,
            declaredSizeBytes: (int) $row->declared_size_bytes,
            status: $row->status,
            removed: $row->deleted_at !== null,
            originalFilename: $row->original_filename,
            etag: $row->verified_etag,
        );
    }
}
