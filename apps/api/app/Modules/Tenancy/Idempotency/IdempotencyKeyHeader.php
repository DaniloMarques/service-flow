<?php

namespace App\Modules\Tenancy\Idempotency;

use App\Support\Http\ProblemException;
use Illuminate\Http\Request;

/**
 * Reads the `Idempotency-Key` header (conventions.md 8.1 and 10): required on POST /work-orders, optional elsewhere.
 * A missing required key is 422 idempotency_key_required; a key that is empty, too long or not printable ASCII is a
 * 422 validation_failed on the header field.
 */
final class IdempotencyKeyHeader
{
    public const HEADER = 'Idempotency-Key';

    public static function from(Request $request, bool $required): ?string
    {
        $value = $request->headers->get(self::HEADER);

        if ($value === null) {
            return $required ? throw new ProblemException('idempotency_key_required') : null;
        }

        $value = trim($value);
        $max = (int) config('serviceflow.idempotency.key_max_length');

        if ($value === '') {
            return $required ? throw new ProblemException('idempotency_key_required') : null;
        }

        if (strlen($value) > $max || preg_match('/^[\x21-\x7E]+$/', $value) !== 1) {
            throw new ProblemException('validation_failed', [
                'errors' => [self::HEADER => [['code' => 'invalid_format', 'message' => 'A chave de idempotência é inválida.']]],
            ]);
        }

        return $value;
    }
}
