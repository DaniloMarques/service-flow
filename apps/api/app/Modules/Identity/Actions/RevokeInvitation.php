<?php

namespace App\Modules\Identity\Actions;

use App\Modules\Audit\Actions\RecordAuditEvent;
use App\Modules\Identity\Models\Invitation;
use App\Modules\Identity\Models\User;
use App\Modules\Notifications\Actions\CancelOpenNotifications;
use App\Support\Http\ProblemException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * Revokes a pending invitation by deleting its row (LAC-04, [PROPOSTA] of the contract): the link answers 410 from then on and
 * the event `invitation.revoked` stays in the audit log. Nothing else in the schema points at the row. An accepted one is
 * final (409). The e-mail still waiting in the outbox is cancelled with it, so the old link is not even sent.
 */
final class RevokeInvitation
{
    public function __construct(private readonly RecordAuditEvent $audit, private readonly CancelOpenNotifications $cancel) {}

    public function handle(User $actor, string $invitationId): void
    {
        DB::transaction(function () use ($actor, $invitationId): void {
            $invitation = Str::isUuid($invitationId) ? Invitation::query()->lockForUpdate()->find($invitationId) : null;
            $invitation ?? throw new ProblemException('not_found');

            Gate::forUser($actor)->authorize('manage', $invitation);

            if ($invitation->accepted_at !== null) {
                throw new ProblemException('invitation_already_accepted');
            }

            $this->cancel->handle('invitation', (string) $invitation->getKey());
            $invitation->delete();
            $this->audit->handle('invitation.revoked', (string) $invitation->getKey());
        });
    }
}
