<?php

namespace App\Modules\Identity\Auth;

use App\Modules\Identity\Models\CompanyUser;
use App\Modules\Identity\Models\User;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Support\Collection;

/**
 * Reads accounts before a tenant is active: by e-mail (login, reset) and the links of one account.
 * `users` is global; the links come through the "own account" branch of the company_user policy.
 */
final class AccountDirectory
{
    public function __construct(private readonly TenantContext $tenant) {}

    public static function normalizeEmail(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    public function findByEmail(string $email): ?User
    {
        return User::query()->where('email', self::normalizeEmail($email))->first();
    }

    public function emailTaken(string $email): bool
    {
        return User::query()->where('email', self::normalizeEmail($email))->exists();
    }

    /**
     * Active links of the account, most recently joined first. The caller decides which one is active.
     *
     * @return Collection<int, CompanyUser>
     */
    public function activeLinks(User $user): Collection
    {
        return $this->tenant->runAsAccount(
            (string) $user->getKey(),
            fn () => CompanyUser::ofAccount($user->getKey())->where('status', 'active')->orderByDesc('joined_at')->get(),
        );
    }

    /**
     * Company opened at sign in. One active link is the normal case (the v1 UI has one company per user);
     * with several links the most recently joined wins [PROPOSTA: the "last access" of auth-authz.md 8 needs
     * a stored value that the v1 does not have].
     */
    public function defaultCompanyId(User $user): ?string
    {
        $link = $this->activeLinks($user)->first();

        return $link === null ? null : (string) $link->company_id;
    }
}
