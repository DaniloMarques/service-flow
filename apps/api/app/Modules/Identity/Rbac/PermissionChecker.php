<?php

namespace App\Modules\Identity\Rbac;

use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\RolePermission;
use App\Modules\Identity\Models\User;
use App\Modules\Tenancy\TenantContext;

/**
 * Answers "can this user do X in the active company". The role comes from the user's link in the
 * active company, so the same account can be Owner in one company and Technician in another.
 * Deny by default: no tenant context, a user other than the one of the context, or an unknown
 * permission all mean no.
 */
final class PermissionChecker
{
    /** @var array<string, array<string, string>> */
    private array $grants = [];

    public function __construct(private readonly TenantContext $tenant) {}

    public function allows(User $user, string $permission): bool
    {
        return $this->scope($user, $permission) !== null;
    }

    /**
     * Scope of the grant ('all', 'own', 'portal') or null when not granted.
     */
    public function scope(User $user, string $permission): ?string
    {
        $companyId = $this->tenant->idOrNull();
        $roleKey = $this->tenant->roleKey();

        if ($companyId === null || $roleKey === null || $this->tenant->userId() !== $user->getKey()) {
            return null;
        }

        return $this->grantsOf($companyId, $roleKey)[$permission] ?? null;
    }

    /**
     * All grants of the user in the active company (permission code => scope), read from the database.
     *
     * @return array<string, string>
     */
    public function grants(User $user): array
    {
        $companyId = $this->tenant->idOrNull();
        $roleKey = $this->tenant->roleKey();

        if ($companyId === null || $roleKey === null || $this->tenant->userId() !== $user->getKey()) {
            return [];
        }

        return $this->grantsOf($companyId, $roleKey);
    }

    public function flush(): void
    {
        $this->grants = [];
    }

    /**
     * @return array<string, string>
     */
    private function grantsOf(string $companyId, string $roleKey): array
    {
        return $this->grants[$companyId.'|'.$roleKey] ??= RolePermission::query()
            ->whereIn('role_id', Role::query()->where('key', $roleKey)->select('id'))
            ->pluck('scope', 'permission_code')
            ->all();
    }
}
