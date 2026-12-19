<?php

namespace App\Modules\Files\Attachments;

/**
 * Port to the attachment rows. MVP implements it over work_order_attachments; until then the proofs of the gates
 * The storage and delivery checks use a table that exists only in the tests (see Poc\PocAttachmentRepository). Every method runs inside
 * the tenant context, so row level security decides what is visible (a row of another company is simply absent).
 */
interface AttachmentRepository
{
    public function find(string $id): ?AttachmentRecord;

    /** Conditional on the row still being pending; false when nothing changed (already decided, idempotent). */
    public function markAvailable(string $id, int $verifiedSizeBytes): bool;

    /** Conditional on the row still being pending; false when nothing changed. */
    public function markRejected(string $id, RejectionReason $reason): bool;
}
