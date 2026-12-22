<?php

namespace App\Modules\Identity\Rbac;

use App\Modules\Identity\Models\Permission;
use App\Modules\Identity\Models\Role;
use Illuminate\Database\Eloquent\Builder;

/**
 * Read side of the permission matrix for the screen "Papéis e permissões" (US-TEN-12, UX-07): the global catalog of permissions
 * with the phase in which each takes effect, and the five system roles of the company with the permissions they hold in the
 * current phase. Read only: there is no way to create or change a role (BR-PER-02). The roles come from `role_permissions`,
 * the table the checks use, so what is shown is what is enforced.
 */
final class RoleCatalog
{
    /** @return Builder<Permission> */
    public function permissions(): Builder
    {
        return Permission::query()->orderBy('module')->orderBy('code');
    }

    /** @return array{code: string, module: string, phase: string, description_key: string, effective: bool} */
    public function permissionItem(Permission $permission): array
    {
        return [
            'code' => $permission->code,
            'module' => $permission->module,
            // The phases are the strings F4, F5 and F6: they compare in order.
            'phase' => $permission->phase,
            'description_key' => $permission->description_key,
            'effective' => $permission->phase <= (string) config('serviceflow.rbac_phase'),
        ];
    }

    /** @return Builder<Role> */
    public function roles(): Builder
    {
        $order = implode(',', array_map(fn (string $key): string => "'$key'", PermissionMatrix::roles()));

        return Role::query()->with('grants')->orderByRaw("array_position(array[$order]::text[], key::text)");
    }

    /** @return array{key: string, name: string, is_system: bool, permissions: list<array{code: string, scope: string}>} */
    public function roleItem(Role $role): array
    {
        return [
            'key' => $role->key,
            'name' => $role->name,
            'is_system' => $role->is_system,
            'permissions' => $role->grants->sortBy('permission_code')->map(fn ($grant): array => ['code' => $grant->permission_code, 'scope' => $grant->scope])->values()->all(),
        ];
    }
}
