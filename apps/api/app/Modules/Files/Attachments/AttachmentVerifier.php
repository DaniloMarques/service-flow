<?php

namespace App\Modules\Files\Attachments;

use App\Modules\Files\Storage\ObjectSeal;
use App\Modules\Files\Storage\ObjectStore;
use App\Modules\Files\Storage\StorageKey;
use RuntimeException;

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
        private readonly ObjectSeal $seal,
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

        if ($result instanceof SealedObject) {
            return $this->attachments->markAvailable($attachment->id, $result->size, $result->etag)
                ? VerificationOutcome::Available
                : VerificationOutcome::Skipped;
        }

        // Delete first: if the delete fails the job retries with the row still pending and the object is not left behind.
        $this->store->delete($attachment->storageKey);

        return $this->attachments->markRejected($attachment->id, $result)
            ? VerificationOutcome::Rejected
            : VerificationOutcome::Skipped;
    }

    /**
     * The size and the ETag of the object when it passes, otherwise the reason it fails. ONE ranged read gives the bytes, the ETag, the size and the
     * type of the same version of the object, so the ETag that is kept is the one of the bytes that were checked.
     */
    private function inspect(AttachmentRecord $attachment): RejectionReason|SealedObject
    {
        $declared = FileSignature::normalize($attachment->contentType);

        if (! in_array($declared, FileSignature::ALLOWED_TYPES, true)) {
            return RejectionReason::InvalidType;
        }

        $object = $this->seal->inspect($attachment->storageKey, FileSignature::PROBE_LENGTH);

        if ($object === null) {
            return RejectionReason::SizeMismatch;
        }
        if ($object->size > FileSignature::MAX_BYTES) {
            return RejectionReason::TooLarge;
        }
        if ($object->size !== $attachment->declaredSizeBytes) {
            return RejectionReason::SizeMismatch;
        }
        if (FileSignature::normalize($object->contentType) !== $declared) {
            return RejectionReason::InvalidType;
        }
        if (FileSignature::detect($object->bytes) !== $declared) {
            return RejectionReason::SignatureMismatch;
        }
        if ($object->etag === '') {
            // An engine that gives no ETag cannot seal the object: fail the job (it retries) instead of marking available what cannot be checked later
            throw new RuntimeException('The storage returned no ETag for the object.');
        }

        return new SealedObject($object->size, $object->etag);
    }
}
