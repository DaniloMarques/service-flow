<?php

namespace App\Modules\Files\Storage;

use DateTimeImmutable;

/**
 * A presigned PUT. The client must send exactly these headers and a body of exactly `contentLength` bytes;
 * Content-Length is added by the HTTP client itself.
 */
final readonly class SignedUpload
{
    public function __construct(
        public string $url,
        public string $contentType,
        public int $contentLength,
        public DateTimeImmutable $expiresAt,
    ) {}

    /** @return array<string, string> */
    public function headers(): array
    {
        return ['Content-Type' => $this->contentType];
    }
}
