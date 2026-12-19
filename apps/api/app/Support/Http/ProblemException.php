<?php

namespace App\Support\Http;

use RuntimeException;

/**
 * Thrown by actions to answer with a catalog problem (for example invalid_credentials) without building HTTP
 * responses inside the domain code. Rendered by ProblemRenderer.
 */
final class ProblemException extends RuntimeException
{
    /**
     * @param  array<string, mixed>  $extensions
     * @param  array<string, string>  $headers
     */
    public function __construct(
        public readonly string $problemCode,
        public readonly array $extensions = [],
        public readonly array $headers = [],
    ) {
        parent::__construct($problemCode);
    }
}
