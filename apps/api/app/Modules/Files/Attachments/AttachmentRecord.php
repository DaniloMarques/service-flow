<?php

namespace App\Modules\Files\Attachments;

/**
 * What the files module needs to know about an attachment row, whatever table holds it (work_order_attachments in
 * MVP). `contentType` is the type recorded in the database: it is the only type ever served.
 */
final readonly class AttachmentRecord
{
    public const PENDING = 'pending';

    public const AVAILABLE = 'available';

    public const REJECTED = 'rejected';

    public function __construct(
        public string $id,
        public string $companyId,
        public string $storageKey,
        public string $contentType,
        public int $declaredSizeBytes,
        public string $status,
        public bool $removed = false,
        public ?string $originalFilename = null,
        /** The ETag of the object as the verification read it: the delivery serves the object only while the storage still reports it. */
        public ?string $etag = null,
    ) {}
}
