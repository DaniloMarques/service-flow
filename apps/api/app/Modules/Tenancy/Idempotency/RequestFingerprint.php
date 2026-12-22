<?php

namespace App\Modules\Tenancy\Idempotency;

/**
 * SHA-256 of the canonical body (data-model.md 5.2 step 1): keys sorted at every level, so the same content in another
 * property order is the same request. Lists keep their order, because for a list the order is content.
 */
final class RequestFingerprint
{
    /**
     * @param  array<string, mixed>  $payload  the validated body, without the Idempotency-Key header
     */
    public static function of(array $payload): string
    {
        return hash('sha256', json_encode(self::canonical($payload), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }

    private static function canonical(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        $value = array_map(self::canonical(...), $value);

        if (! array_is_list($value)) {
            ksort($value);
        }

        return $value;
    }
}
