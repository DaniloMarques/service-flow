<?php

namespace App\Modules\Identity\Actions;

use App\Modules\Audit\Actions\RecordAuditEvent;
use App\Modules\Identity\Invitations\InvitationToken;
use App\Modules\Identity\Models\Invitation;
use App\Modules\Identity\Models\User;
use App\Support\Http\ProblemException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * Resends an invitation (US-TEN-08, BR-USR-02): a new token and a new seven days on the same row, so the previous link stops
 * working, and a new message in the outbox. It also revives an expired invitation and one whose e-mail failed. The token in
 * the clear cannot be read back from the database, so a resend is the only way to recover a lost link. An accepted invitation
 * is final (409).
 */
final class ResendInvitation
{
    public function __construct(private readonly SendInvitation $send, private readonly RecordAuditEvent $audit) {}

    public function handle(User $actor, string $invitationId): Invitation
    {
        return DB::transaction(function () use ($actor, $invitationId): Invitation {
            $invitation = Str::isUuid($invitationId) ? Invitation::query()->lockForUpdate()->find($invitationId) : null;
            $invitation ?? throw new ProblemException('not_found');

            Gate::forUser($actor)->authorize('manage', $invitation);

            if ($invitation->accepted_at !== null) {
                throw new ProblemException('invitation_already_accepted');
            }

            $token = InvitationToken::generate();
            $tokenHash = InvitationToken::hash($token);
            $invitation->forceFill([
                'token_hash' => $tokenHash,
                'expires_at' => now()->addDays((int) config('serviceflow.invitations.ttl_days')),
                'last_sent_at' => now(),
            ])->save();

            $this->audit->handle('invitation.resent', (string) $invitation->getKey());
            $this->send->handle($invitation, $token, $tokenHash, $actor);

            return $invitation;
        });
    }
}
