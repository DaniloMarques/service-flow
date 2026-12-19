<?php

namespace App\Modules\Files\Attachments;

/** Binary signatures (magic bytes) of the four allowed types (async-cache-files.md 4.3, BR-WO-42). */
final class FileSignature
{
    public const MAX_BYTES = 10 * 1024 * 1024;

    /** Bytes the verifier reads: enough for the longest signature (WebP needs 12). */
    public const PROBE_LENGTH = 16;

    public const ALLOWED_TYPES = ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'];

    /** The media type the bytes say they are, or null when they match none of the allowed types. */
    public static function detect(string $head): ?string
    {
        return match (true) {
            str_starts_with($head, "\xFF\xD8\xFF") => 'image/jpeg',
            str_starts_with($head, "\x89PNG") => 'image/png',
            str_starts_with($head, 'RIFF') && substr($head, 8, 4) === 'WEBP' => 'image/webp',
            str_starts_with($head, '%PDF-') => 'application/pdf',
            default => null,
        };
    }

    public static function isImage(string $contentType): bool
    {
        return in_array(strtolower($contentType), ['image/jpeg', 'image/png', 'image/webp'], true);
    }

    /** `image/jpeg; charset=x` becomes `image/jpeg`. */
    public static function normalize(string $contentType): string
    {
        return strtolower(trim(explode(';', $contentType)[0]));
    }
}
