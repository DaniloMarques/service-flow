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
 * Reactivates a deactivated link without a new invitation (US-TEN-10, LAC-05), with the same limits as deactivating. A technician
 * profile comes back active only when the role of the link is still `technician`; the locks go link first, then profile. The API does not look at the links of the account in other companies (BR-USR-11): the one company
 * rule of the v1 interface is applied at login and at acceptance.
 */
final class ReactivateUser
{
    public function __construct(
        private readonly Members $members,
        private readonly TechnicianLifecycle $technicians,
        private readonly RecordAuditEvent $audit,
    ) {}

    public function handle(User $actor, string $userId): CompanyUser
    {
        DB::transaction(function () use ($actor, $userId): void {
            $member = $this->members->lock($userId);

            Gate::forUser($actor)->authorize('reactivate', $member);

            if ($member->status === 'active') {
                throw new ProblemException('user_already_active');
            }

            CompanyUser::query()->where('user_id', $member->user_id)->update([
                'status' => 'active',
                'deactivated_at' => null,
                'deactivated_by' => null,
            ]);

            $this->technicians->reactivateProfile((string) $member->user_id);
            $this->audit->handle('user.reactivated', (string) $member->user_id);
        });

        return $this->members->find($userId);
    }
}
