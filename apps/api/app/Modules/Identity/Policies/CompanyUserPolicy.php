<?php

namespace App\Modules\Identity\Policies;

use App\Modules\Identity\Models\CompanyUser;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Rbac\RoleHierarchy;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Auth\Access\Response;

/**
 * What the actor may do to a member of the company (BR-USR-03, BR-PER-10, BR-TEN-12). It runs after the route permission
 * (`users.manage`) and after the member was found in the company (404 otherwise). A denial carries the code of the contract
 * (`owner_protected`, `role_hierarchy_violation`), which ProblemRenderer turns into the 403 problem.
 */
final class CompanyUserPolicy
{
    public function __construct(private readonly TenantContext $tenant) {}

    public function changeRole(User $actor, CompanyUser $target, string $newRole): Response
    {
        return $this->manages($target)
            ?? (RoleHierarchy::canManage($this->tenant->roleKey(), $newRole) ? Response::allow() : $this->hierarchy());
    }

    public function deactivate(User $actor, CompanyUser $target): Response
    {
        return $this->manages($target) ?? Response::allow();
    }

    public function reactivate(User $actor, CompanyUser $target): Response
    {
        return $this->manages($target) ?? Response::allow();
    }

    /** A denial, or null when the actor's role may manage the role of the target. */
    private function manages(CompanyUser $target): ?Response
    {
        if ($target->role_key === 'owner') {
            return Response::deny('', 'owner_protected');
        }

        return RoleHierarchy::canManage($this->tenant->roleKey(), $target->role_key) ? null : $this->hierarchy();
    }

    private function hierarchy(): Response
    {
        return Response::deny('', 'role_hierarchy_violation');
    }
}
