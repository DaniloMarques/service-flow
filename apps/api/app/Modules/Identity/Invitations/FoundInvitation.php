<?php

namespace App\Modules\Identity\Invitations;

use Carbon\CarbonImmutable;

/** What `auth_find_invitation` returns for a valid token: enough to set the tenant and to ask the invited person for a password. */
final readonly class FoundInvitation
{
    public function __construct(
        public string $id,
        public string $companyId,
        public string $email,
        public string $roleKey,
        public CarbonImmutable $expiresAt,
        public string $createdBy,
    ) {}
}
