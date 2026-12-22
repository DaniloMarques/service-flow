<?php

namespace App\Modules\Tenancy\Idempotency;

/**
 * Result of a protected creation. `replayed` is true when the stored response of an earlier request is returned: the
 * controller then adds the `Idempotency-Replayed: true` header (conventions.md 10).
 */
final readonly class IdempotentOutcome
{
    /**
     * @param  array<string, mixed>  $body
     */
    public function __construct(
        public bool $replayed,
        public int $status,
        public array $body,
    ) {}
}
