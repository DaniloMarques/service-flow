<?php

namespace App\Modules\Files\Attachments;

/**
 * Port to the attachment rows. MVP implements it over work_order_attachments (WorkOrders\Support\OrderAttachments); the proofs of the gates
 * The storage and delivery checks still use a table that exists only in the tests (see Poc\PocAttachmentRepository). Every method runs inside
 * the tenant context, so row level security decides what is visible (a row of another company is simply absent).
 */
interface AttachmentRepository
{
    /**
     * The name under which the module that owns the table (WorkOrders) binds the real repository. Files cannot depend on it, so its provider
     * resolves this name when the proof routes are off (see FilesServiceProvider).
     */
    public const PRODUCTION = 'files.attachments.production';

    public function find(string $id): ?AttachmentRecord;

    /**
     * Conditional on the row still being pending; false when nothing changed (already decided, idempotent). `$etag` is the one of the object
     * that was checked, kept so the delivery can tell it from an object written over it later.
     */
    public function markAvailable(string $id, int $verifiedSizeBytes, string $etag): bool;

    /** Conditional on the row still being pending; false when nothing changed. */
    public function markRejected(string $id, RejectionReason $reason): bool;
}
