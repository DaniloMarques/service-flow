<?php

namespace App\Modules\Identity\Auth;

use App\Modules\Identity\Models\RememberToken;
use Carbon\CarbonImmutable;

final class RememberedDevice
{
    public function __construct(
        public readonly string $tokenId,
        public readonly CarbonImmutable $issuedAt,
        public readonly CarbonImmutable $expiresAt,
    ) {}

    public static function from(RememberToken $token): self
    {
        return new self((string) $token->getKey(), CarbonImmutable::parse($token->issued_at), CarbonImmutable::parse($token->expires_at));
    }
}
