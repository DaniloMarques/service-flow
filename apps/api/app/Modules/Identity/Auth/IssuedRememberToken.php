<?php

namespace App\Modules\Identity\Auth;

use Carbon\CarbonImmutable;

final class IssuedRememberToken
{
    public function __construct(
        public readonly string $id,
        public readonly string $secret,
        public readonly CarbonImmutable $issuedAt,
        public readonly CarbonImmutable $expiresAt,
    ) {}

    /** Value of the cookie: "id.secret". The secret exists only here and in the browser. */
    public function cookieValue(): string
    {
        return $this->id.'.'.$this->secret;
    }
}
