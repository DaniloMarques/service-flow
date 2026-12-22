<?php

namespace App\Modules\Identity\Actions;

use App\Modules\Audit\Actions\RecordAuditEvent;
use App\Modules\Identity\Auth\AccountDirectory;
use App\Modules\Identity\Invitations\InvitationToken;
use App\Modules\Identity\Models\CompanyUser;
use App\Modules\Identity\Models\Invitation;
use App\Modules\Identity\Models\User;
use App\Modules\Tenancy\TenantContext;
use App\Support\Http\ProblemException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Invites a person by e-mail with a role (US-TEN-06, BR-USR-02, BR-USR-03, BR-USR-11). The answer is neutral: the same for an
 * e-mail without an account, with an account in another company, or with an account without a link, because the accounts of
 * other companies are never looked at. The one conflict told is the own company's: an active member (409).
 * An e-mail that already has a pending invitation is invited again through the same row: a new token and a new expiry, which
 * ends the previous link (the same path as a resend), so it needs the same authority as resending or revoking that invitation
 * (403 `invitation_role_not_allowed`) and the actor becomes the one who invited. The e-mail itself goes through the outbox, after the commit.
 */
final class CreateInvitation
{
    public function __construct(
        private readonly TenantContext $tenant,
        private readonly SendInvitation $send,
        private readonly RecordAuditEvent $audit,
    ) {}

    public function handle(User $actor, string $email, string $roleKey): Invitation
    {
        Gate::forUser($actor)->authorize('create', [Invitation::class, $roleKey]);

        $email = AccountDirectory::normalizeEmail($email);

        $isMember = CompanyUser::query()
            ->join('users', 'users.id', '=', 'company_user.user_id')
            ->where('users.email', $email)
            ->where('company_user.status', 'active')
            ->exists();
        if ($isMember) {
            throw new ProblemException('user_already_member');
        }

        try {
            return DB::transaction(fn (): Invitation => $this->issue($actor, $email, $roleKey));
        } catch (UniqueConstraintViolationException) {
            // Two invitations of the same e-mail at the same moment: the second one lost at the unique index and rotates the first.
            return DB::transaction(fn (): Invitation => $this->issue($actor, $email, $roleKey));
        }
    }

    private function issue(User $actor, string $email, string $roleKey): Invitation
    {
        $token = InvitationToken::generate();
        $tokenHash = InvitationToken::hash($token);
        $pending = Invitation::query()->where('email', $email)->whereNull('accepted_at')->lockForUpdate()->first();

        $fields = [
            'role_key' => $roleKey,
            'token_hash' => $tokenHash,
            'expires_at' => now()->addDays((int) config('serviceflow.invitations.ttl_days')),
            'last_sent_at' => now(),
        ];

        if ($pending === null) {
            $invitation = Invitation::query()->create([...$fields, 'email' => $email, 'created_by' => $this->tenant->userId()]);
            $this->audit->handle('invitation.created', (string) $invitation->getKey(), ['email' => ['old' => null, 'new' => $email], 'role_key' => ['old' => null, 'new' => $roleKey]]);
        } else {
            Gate::forUser($actor)->authorize('manage', $pending);
            $oldRole = $pending->role_key;
            $pending->forceFill([...$fields, 'created_by' => $this->tenant->userId()])->save();
            $invitation = $pending;
            $this->audit->handle('invitation.resent', (string) $invitation->getKey(), $oldRole === $roleKey ? [] : ['role_key' => ['old' => $oldRole, 'new' => $roleKey]]);
        }

        $this->send->handle($invitation, $token, $tokenHash, $actor);

        return $invitation;
    }
}
