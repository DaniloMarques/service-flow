<?php

namespace App\Support\Http;

use Carbon\CarbonImmutable;

/** An instant as the API writes it: UTC, RFC 3339, `Z` suffix, whole seconds (conventions.md 3.1). */
final class Instant
{
    public static function format(mixed $value): string
    {
        return CarbonImmutable::parse($value)->utc()->format('Y-m-d\TH:i:s\Z');
    }

    public static function formatOrNull(mixed $value): ?string
    {
        return $value === null ? null : self::format($value);
    }
}
