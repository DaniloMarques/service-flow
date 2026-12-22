<?php

namespace App\Modules\Files\Branding;

/** A logo object that passed the checks of LogoUploads::verify(): its key, the verified content type and size, and the ETag it had when it was verified (the delivery compares it). */
final readonly class VerifiedLogo
{
    public function __construct(public string $key, public string $contentType, public int $sizeBytes, public string $etag) {}
}
