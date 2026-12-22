<?php

namespace App\Modules\Identity\Actions;

use App\Modules\Audit\Actions\RecordAuditEvent;
use App\Modules\Identity\Contracts\TechnicianLifecycle;
use App\Modules\Identity\Models\CompanyUser;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Users\Members;
use App\Support\Http\ProblemException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Changes the role of a member (US-TEN-09, BR-USR-03, BR-PER-10, BR-TEN-12). The member is found in this company first (404),
 * then the policy decides what the actor's role may do to the target (403: the Owner is protected, the Administrator only
 * handles Dispatcher and Technician). A technician with active orders cannot leave the role (409 with the list, BR-TEC-03,
 * LAC-11); without orders the profile is deactivated in the same transaction. The new role holds from the next request, which
 * reads the link again. The same role is not an error and records nothing.
 */
final class ChangeUserRole
{
    public function __construct(
        private readonly Members $members,
        private readonly TechnicianLifecycle $technicians,
        private readonly RecordAuditEvent $audit,
    ) {}

    public function handle(User $actor, string $userId, string $roleKey): CompanyUser
    {
        $member = $this->members->find($userId);

        Gate::forUser($actor)->authorize('changeRole', [$member, $roleKey]);

        if ($member->role_key === $roleKey) {
            return $member;
        }

        $leavesTechnician = $member->role_key === 'technician';
        if ($leavesTechnician) {
            $blocking = $this->technicians->activeOrders((string) $member->user_id);
            if ($blocking['total'] > 0) {
                throw new ProblemException('technician_has_active_orders', ['blocking_orders' => $blocking['orders'], 'blocking_orders_total' => $blocking['total']]);
            }
        }

        DB::transaction(function () use ($member, $roleKey, $leavesTechnician): void {
            CompanyUser::query()->where('user_id', $member->user_id)->update(['role_key' => $roleKey]);

            if ($leavesTechnician) {
                $this->technicians->deactivateProfile((string) $member->user_id);
            }

            $this->audit->handle('user.role_changed', (string) $member->user_id, ['role_key' => ['old' => $member->role_key, 'new' => $roleKey]]);
        });

        return $this->members->find($userId);
    }
}
