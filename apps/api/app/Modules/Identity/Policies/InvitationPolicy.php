<?php

namespace App\Modules\Identity\Policies;

use App\Modules\Identity\Models\Invitation;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Rbac\RoleHierarchy;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Auth\Access\Response;

/**
 * Which roles the actor may invite (BR-USR-03): the Owner invites Administrator, Dispatcher and Technician, the Administrator
 * only Dispatcher and Technician. Resending or revoking follows the role the invitation carries. The route permission
 * (`users.manage`) already kept out the Dispatcher and the Technician.
 */
final class InvitationPolicy
{
    public function __construct(private readonly TenantContext $tenant) {}

    public function create(User $actor, string $roleKey): Response
    {
        return $this->allowsRole($roleKey);
    }

    public function manage(User $actor, Invitation $invitation): Response
    {
        return $this->allowsRole($invitation->role_key);
    }

    private function allowsRole(string $roleKey): Response
    {
        return RoleHierarchy::canManage($this->tenant->roleKey(), $roleKey)
            ? Response::allow()
            : Response::deny('', 'invitation_role_not_allowed');
    }
}
