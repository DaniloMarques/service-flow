<?php

namespace App\Modules\Identity\Auth;

use App\Modules\Identity\Models\RememberToken;

/** Result of looking a remember cookie up: valid, expired (limit of 30 days passed) or missing (never existed or revoked). */
final class RememberLookup
{
    private function __construct(public readonly string $state, public readonly ?RememberToken $token) {}

    public static function valid(RememberToken $token): self
    {
        return new self('valid', $token);
    }

    public static function expired(RememberToken $token): self
    {
        return new self('expired', $token);
    }

    public static function missing(): self
    {
        return new self('missing', null);
    }

    public function isValid(): bool
    {
        return $this->state === 'valid';
    }
}
