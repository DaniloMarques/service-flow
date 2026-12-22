<?php

namespace App\Modules\Notifications;

use Carbon\CarbonInterface;

/**
 * Everything the invitation e-mail needs, handed over by the Identity module that owns the invitation. The token is the
 * secret: it goes into the encrypted job payload and into the message, and nowhere else.
 */
final readonly class InvitationEmail
{
    public function __construct(
        public string $invitationId,
        public string $recipientEmail,
        public string $token,
        public string $tokenHash,
        public string $companyName,
        public string $locale,
        public string $roleKey,
        public string $inviterName,
        public CarbonInterface $expiresAt,
    ) {}
}
