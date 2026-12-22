<?php

namespace App\Modules\Identity\Actions;

use App\Modules\Identity\Auth\AccountDirectory;
use App\Modules\Identity\Invitations\InvitationLookup;
use App\Modules\Tenancy\Models\Company;
use App\Modules\Tenancy\TenantContext;
use App\Support\Http\Instant;
use App\Support\Http\ProblemException;

/**
 * The public look at an invitation link (US-TEN-07, SCR-05): what the screen needs to choose its layout and nothing more, to
 * whoever holds the token: the company name, the role, the masked e-mail, whether the account exists and the expiry. Every
 * token that does not open an invitation (malformed, unknown, used, replaced, expired) answers the same 410.
 */
final class PreviewInvitation
{
    public function __construct(
        private readonly InvitationLookup $lookup,
        private readonly AccountDirectory $accounts,
        private readonly TenantContext $tenant,
    ) {}

    /** @return array{company_name: string, role_key: string, email_masked: string, account_exists: bool, expires_at: string} */
    public function handle(string $token): array
    {
        $invitation = $this->lookup->find($token) ?? throw new ProblemException('invitation_invalid');

        $companyName = $this->tenant->run($invitation->companyId, fn (): string => (string) Company::query()->whereKey($invitation->companyId)->value('name'));

        return [
            'company_name' => $companyName,
            'role_key' => $invitation->roleKey,
            'email_masked' => self::mask($invitation->email),
            'account_exists' => $this->accounts->emailTaken($invitation->email),
            'expires_at' => Instant::format($invitation->expiresAt),
        ];
    }

    /** `jonas@exemplo.com` becomes `j***@exemplo.com` (UX-03). */
    public static function mask(string $email): string
    {
        [$local, $domain] = array_pad(explode('@', $email, 2), 2, '');

        return mb_substr($local, 0, 1).'***@'.$domain;
    }
}
