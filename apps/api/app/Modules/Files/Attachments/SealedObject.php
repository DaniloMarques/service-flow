<?php

namespace App\Modules\Files\Attachments;

/** An object that passed the verification: its real size and the ETag of the version that was checked. */
final readonly class SealedObject
{
    public function __construct(public int $size, public string $etag) {}
}
