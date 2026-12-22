<?php

namespace App\Modules\Tenancy\Idempotency;

/**
 * What a protected creation returns to RunIdempotently: the response to store and to replay, and the resource it made.
 * The body is kept for 24 hours as it is, so it must never carry a CPF, a CNPJ or any other value that is not public
 * to the user who repeats the request (data-model.md 5.2).
 */
final readonly class IdempotentResponse
{
    /**
     * @param  array<string, mixed>  $body
     */
    public function __construct(
        public int $status,
        public array $body,
        public string $resourceType,
        public string $resourceId,
    ) {}
}
