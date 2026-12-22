<?php

namespace App\Modules\Identity\Actions;

use App\Modules\Audit\Actions\RecordAuditEvent;
use App\Modules\Identity\Auth\RememberTokens;
use App\Modules\Identity\Contracts\TechnicianLifecycle;
use App\Modules\Identity\Models\CompanyUser;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Users\Members;
use App\Modules\Tenancy\TenantContext;
use App\Support\Http\ProblemException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

/**
 * Deactivates the link of a member with this company (US-TEN-10, BR-USR-06): the account and the links in other companies stay,
 * the row stays (the authorship of history and audit depends on it). The next request of the user finds no active link and ends
 * with 401 session_revoked (ApplyTenantContext), login is refused, and the remembered devices are revoked now.
 * Order of the refusals: yourself (the Owner is told the Owner cannot be deactivated), then what the role may do (403), then the
 * orders of the technician profile (409 with the list, BR-TEC-03: by the profile, whatever the role).
 * Order of locks, the same in every action that touches a member and a profile: the link, then the profile, then the orders
 * are read, all in one transaction.
 */
final class DeactivateUser
{
    public function __construct(
        private readonly Members $members,
        private readonly TenantContext $tenant,
        private readonly TechnicianLifecycle $technicians,
        private readonly RememberTokens $devices,
        private readonly RecordAuditEvent $audit,
    ) {}

    public function handle(User $actor, string $userId): CompanyUser
    {
        $changed = DB::transaction(function () use ($actor, $userId): bool {
            $member = $this->members->lock($userId);

            if ((string) $member->user_id === (string) $actor->getKey()) {
                throw new ProblemException($member->role_key === 'owner' ? 'owner_cannot_be_deactivated' : 'cannot_deactivate_self');
            }

            Gate::forUser($actor)->authorize('deactivate', $member);

            if ($member->status === 'inactive') {
                return false;
            }

            $this->technicians->lockProfile((string) $member->user_id);
            $blocking = $this->technicians->activeOrders((string) $member->user_id);
            if ($blocking['total'] > 0) {
                throw new ProblemException('technician_has_active_orders', ['blocking_orders' => $blocking['orders'], 'blocking_orders_total' => $blocking['total']]);
            }

            CompanyUser::query()->where('user_id', $member->user_id)->update([
                'status' => 'inactive',
                'deactivated_at' => now(),
                'deactivated_by' => $this->tenant->userId(),
            ]);

            $this->technicians->deactivateProfile((string) $member->user_id);
            $this->audit->handle('user.deactivated', (string) $member->user_id);

            return true;
        });

        if ($changed) {
            $this->devices->revokeAll($userId);
        }

        return $this->members->find($userId);
    }
}
