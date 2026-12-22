<?php

namespace App\Modules\Files\Attachments;

use App\Modules\Files\Storage\ObjectStore;
use App\Modules\Files\Storage\StorageKey;

/**
 * Looks at the stored object, not at what the client declared (BR-WO-42): real size, content type of the
 * object, and the binary signature of the first bytes. An object that fails is deleted from the bucket and the row is
 * marked rejected. It does not depend on the presigned PUT having been strict: it is the barrier that always holds.
 */
final class AttachmentVerifier
{
    public function __construct(
        private readonly AttachmentRepository $attachments,
        private readonly ObjectStore $store,
        private readonly StorageKey $keys,
    ) {}

    public function verify(string $attachmentId): VerificationOutcome
    {
        $attachment = $this->attachments->find($attachmentId);

        if ($attachment === null || $attachment->removed || $attachment->status !== AttachmentRecord::PENDING) {
            return VerificationOutcome::Skipped;
        }

        // A row whose key points outside the company is tampered data: fail the job, touch no object (ISO-58)
        $this->keys->assertOwned($attachment->storageKey);

        $result = $this->inspect($attachment);

        if (is_int($result)) {
            return $this->attachments->markAvailable($attachment->id, $result)
                ? VerificationOutcome::Available
                : VerificationOutcome::Skipped;
        }

        // Delete first: if the delete fails the job retries with the row still pending and the object is not left behind.
        $this->store->delete($attachment->storageKey);

        return $this->attachments->markRejected($attachment->id, $result)
            ? VerificationOutcome::Rejected
            : VerificationOutcome::Skipped;
    }

    /** The verified size in bytes when the object passes, otherwise the reason it fails. */
    private function inspect(AttachmentRecord $attachment): RejectionReason|int
    {
        $declared = FileSignature::normalize($attachment->contentType);

        if (! in_array($declared, FileSignature::ALLOWED_TYPES, true)) {
            return RejectionReason::InvalidType;
        }

        $head = $this->store->head($attachment->storageKey);

        if ($head === null) {
            return RejectionReason::SizeMismatch;
        }
        if ($head->size > FileSignature::MAX_BYTES) {
            return RejectionReason::TooLarge;
        }
        if ($head->size !== $attachment->declaredSizeBytes) {
            return RejectionReason::SizeMismatch;
        }
        if (FileSignature::normalize($head->contentType) !== $declared) {
            return RejectionReason::InvalidType;
        }

        $bytes = $this->store->firstBytes($attachment->storageKey, FileSignature::PROBE_LENGTH);

        return FileSignature::detect($bytes) === $declared ? $head->size : RejectionReason::SignatureMismatch;
    }
}
