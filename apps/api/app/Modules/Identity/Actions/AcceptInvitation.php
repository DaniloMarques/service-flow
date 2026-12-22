<?php

namespace App\Modules\Identity\Actions;

use App\Modules\Audit\Actions\RecordAuditEvent;
use App\Modules\Identity\Auth\AccountDirectory;
use App\Modules\Identity\Auth\AuthEvents;
use App\Modules\Identity\Auth\LoginThrottle;
use App\Modules\Identity\Auth\SessionManager;
use App\Modules\Identity\Contracts\TechnicianLifecycle;
use App\Modules\Identity\Invitations\FoundInvitation;
use App\Modules\Identity\Invitations\InvitationLookup;
use App\Modules\Identity\Models\CompanyUser;
use App\Modules\Identity\Models\Invitation;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Rules\StrongPassword;
use App\Modules\Notifications\Actions\CancelOpenNotifications;
use App\Modules\Tenancy\TenantContext;
use App\Support\Http\Problem;
use App\Support\Http\ProblemCatalog;
use App\Support\Http\ProblemException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;

/**
 * Accepts an invitation (US-TEN-07, BR-USR-02, BR-USR-11) and opens the session in the company of the invitation.
 *
 * The token is the only key: the function `auth_find_invitation` finds the row without a tenant, then the tenant is set to the
 * company of the invitation and everything else runs as `sf_app` under row level security. The invitation row is locked, so two
 * requests with the same token cannot both succeed. A new account gets the name and the password it sends (the invitation proves
 * the e-mail, so it is verified); an existing account proves itself with its current password, which is not changed, and an account
 * that is active in another company is refused (v1 has one company per account, 409) only after the password was right, so that
 * only the owner of the e-mail learns it (BR-USR-11). The role and the company are the invitation's, never the client's.
 */
final class AcceptInvitation
{
    public function __construct(
        private readonly InvitationLookup $lookup,
        private readonly AccountDirectory $accounts,
        private readonly TenantContext $tenant,
        private readonly SessionManager $sessions,
        private readonly LoginThrottle $throttle,
        private readonly RecordAuditEvent $audit,
        private readonly CancelOpenNotifications $cancel,
        private readonly AuthEvents $events,
        private readonly TechnicianLifecycle $technicians,
    ) {}

    public function handle(Request $request, string $token, ?string $name, string $password): User
    {
        $found = $this->lookup->find($token) ?? throw new ProblemException('invitation_invalid');

        try {
            $user = $this->tenant->run($found->companyId, fn (): User => DB::transaction(fn (): User => $this->accept($request, $found, $name, $password)));
        } finally {
            $this->tenant->clear();
        }

        $this->throttle->succeeded($found->email, (string) $request->ip());
        $user->forceFill(['last_login_at' => now()])->save();
        $this->sessions->start($request, $user, $found->companyId, remember: false);
        $this->events->log('auth.invitation.accepted', $request, (string) $user->getKey(), $found->companyId);

        return $user;
    }

    private function accept(Request $request, FoundInvitation $found, ?string $name, string $password): User
    {
        $invitation = Invitation::query()->lockForUpdate()->find($found->id);

        // Accepted by a request that was faster, revoked, or replaced by a resend while this one waited for the lock.
        if ($invitation === null || $invitation->accepted_at !== null || $invitation->expires_at->isPast()) {
            throw new ProblemException('invitation_invalid');
        }

        $user = $this->accounts->findByEmail($invitation->email);

        if ($user === null) {
            $user = $this->createAccount($invitation, $name, $password);
            CompanyUser::query()->create(['user_id' => $user->getKey(), 'role_key' => $invitation->role_key, 'invited_by' => $invitation->created_by]);
        } else {
            $this->link($request, $invitation, $user, $password);
        }

        $invitation->forceFill(['accepted_at' => now(), 'accepted_user_id' => $user->getKey()])->save();
        $this->cancel->handle('invitation', (string) $invitation->getKey());

        // The acting user of the audit event is the person who just joined: the link exists now.
        $this->tenant->set($this->tenant->id(), (string) $user->getKey(), $invitation->role_key);
        $this->audit->handle('invitation.accepted', (string) $invitation->getKey(), ['role_key' => ['old' => null, 'new' => $invitation->role_key]]);

        return $user;
    }

    /** A new account: the name is required and the password follows the policy of BR-USR-07. */
    private function createAccount(Invitation $invitation, ?string $name, string $password): User
    {
        Validator::make(
            ['name' => $name, 'password' => $password],
            ['name' => ['required', 'string', 'min:2', 'max:150'], 'password' => ['required', 'string', 'max:128', new StrongPassword]],
        )->validate();

        try {
            $user = (new User)->forceFill([
                'name' => trim((string) $name),
                'email' => $invitation->email,
                'password' => $password,
                'email_verified_at' => now(),
            ]);
            $user->save();
        } catch (UniqueConstraintViolationException) {
            // The e-mail got an account between the look-up and now (another invitation accepted at the same moment).
            throw new ProblemException('invitation_account_conflict');
        }

        return $user;
    }

    /** An existing account: the current password proves it, the link is created or, for a former member, reactivated. */
    private function link(Request $request, Invitation $invitation, User $user, string $password): void
    {
        // The password of an account is guessed here as at the login: the same lock after the same failures (BR-SEC-02)
        $locked = $this->throttle->lockedFor($invitation->email, (string) $request->ip());
        if ($locked !== null) {
            throw new ProblemException('rate_limited', ['retry_after_seconds' => $locked], ['Retry-After' => (string) $locked]);
        }

        if (! Hash::check($password, $user->password)) {
            $this->throttle->failed($invitation->email, (string) $request->ip());

            // 422 with the field error too: the contract answers this call with the validation shape.
            throw new ProblemException('invalid_credentials', ['errors' => ['password' => [[
                'code' => 'current_password_invalid',
                'message' => ProblemCatalog::fieldMessage('current_password_invalid', Problem::locale($request)),
            ]]]]);
        }

        $activeElsewhere = $this->accounts->activeLinks($user)->contains(fn (CompanyUser $link): bool => (string) $link->company_id !== $this->tenant->id() && $link->role_key !== 'customer');
        if ($activeElsewhere) {
            throw new ProblemException('invitation_account_conflict');
        }

        // The link is read under its lock, the first of the order link, then profile: what is read here is what is changed below
        $own = CompanyUser::query()->where('user_id', $user->getKey())->lockForUpdate()->first();

        if ($own === null) {
            CompanyUser::query()->create(['user_id' => $user->getKey(), 'role_key' => $invitation->role_key, 'invited_by' => $invitation->created_by]);
        } elseif ($own->status === 'active') {
            // Already a member: there is nothing to accept (invitations to members are refused when they are made).
            throw new ProblemException('invitation_invalid');
        } else {
            CompanyUser::query()->where('user_id', $user->getKey())->update([
                'role_key' => $invitation->role_key,
                'status' => 'active',
                'deactivated_at' => null,
                'deactivated_by' => null,
                'invited_by' => $invitation->created_by,
            ]);

            // A former technician invited as a technician again gets the profile back; for any other role it stays inactive
            $this->technicians->reactivateProfile((string) $user->getKey());
        }
    }
}
