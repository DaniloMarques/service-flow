<?php

namespace App\Modules\Identity\Actions;

use App\Modules\Identity\Models\Invitation;
use App\Modules\Identity\Models\User;
use App\Modules\Notifications\Actions\CancelOpenNotifications;
use App\Modules\Notifications\Actions\QueueInvitationEmail;
use App\Modules\Notifications\InvitationEmail;
use App\Modules\Tenancy\Models\Company;
use App\Modules\Tenancy\TenantContext;

/**
 * Hands one invitation, with its fresh token, to the outbox of the Notifications module (BR-NOT-04), after cancelling the
 * messages of the previous token that are still waiting. Runs inside the
 * transaction of the create or the resend. The token in the clear exists only here, in the encrypted job and in the e-mail.
 */
final class SendInvitation
{
    public function __construct(
        private readonly TenantContext $tenant,
        private readonly QueueInvitationEmail $outbox,
        private readonly CancelOpenNotifications $cancel,
    ) {}

    public function handle(Invitation $invitation, string $token, string $tokenHash, User $inviter): void
    {
        $company = Company::query()->findOrFail($this->tenant->id());

        // A message of the previous token that has not left yet must not leave: its link no longer opens anything.
        $this->cancel->handle('invitation', (string) $invitation->getKey());

        $this->outbox->handle(new InvitationEmail(
            invitationId: (string) $invitation->getKey(),
            recipientEmail: $invitation->email,
            token: $token,
            tokenHash: $tokenHash,
            companyName: $company->name,
            locale: $company->locale,
            roleKey: $invitation->role_key,
            inviterName: $inviter->name,
            expiresAt: $invitation->expires_at,
        ));
    }
}
