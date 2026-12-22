<?php

namespace App\Modules\Files\Poc;

use App\Modules\Files\Attachments\AttachmentRecord;
use App\Modules\Files\Attachments\AttachmentRepository;
use App\Modules\Files\Attachments\RejectionReason;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * PROOF ONLY (the delivery proofs). Reads and writes `tests_attachments`, a table that the tests create as sf_owner
 * with row level security and that exists in no migration: work_order_attachments is a MVP table. This class is
 * only reachable while FILES_POC_ROUTES is on (never in production, see FilesServiceProvider), and MVP replaces
 * it with the real repository. `assigned_user_id` stands for "the technician assigned to the order".
 */
final class PocAttachmentRepository implements AttachmentRepository
{
    public const TABLE = 'tests_attachments';

    public function find(string $id): ?AttachmentRecord
    {
        $row = DB::table(self::TABLE)->where('id', $id)->first();

        return $row instanceof stdClass ? $this->record($row) : null;
    }

    public function assignedUserId(string $id): ?string
    {
        $value = DB::table(self::TABLE)->where('id', $id)->value('assigned_user_id');

        return is_string($value) ? $value : null;
    }

    public function markAvailable(string $id, int $verifiedSizeBytes, string $etag): bool
    {
        return DB::table(self::TABLE)->where('id', $id)->where('status', AttachmentRecord::PENDING)
            ->update(['status' => AttachmentRecord::AVAILABLE, 'verified_size_bytes' => $verifiedSizeBytes, 'verified_etag' => $etag]) === 1;
    }

    public function markRejected(string $id, RejectionReason $reason): bool
    {
        return DB::table(self::TABLE)->where('id', $id)->where('status', AttachmentRecord::PENDING)
            ->update(['status' => AttachmentRecord::REJECTED, 'rejection_reason' => $reason->value]) === 1;
    }

    private function record(stdClass $row): AttachmentRecord
    {
        return new AttachmentRecord(
            id: (string) $row->id,
            companyId: (string) $row->company_id,
            storageKey: (string) $row->storage_key,
            contentType: (string) $row->content_type,
            declaredSizeBytes: (int) $row->declared_size_bytes,
            status: (string) $row->status,
            removed: $row->deleted_at !== null,
            originalFilename: $row->original_filename === null ? null : (string) $row->original_filename,
            etag: $row->verified_etag === null ? null : (string) $row->verified_etag,
        );
    }
}
