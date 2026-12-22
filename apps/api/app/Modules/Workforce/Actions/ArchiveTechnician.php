<?php

namespace App\Modules\Workforce\Actions;

use App\Modules\Audit\Actions\RecordAuditEvent;
use App\Modules\Identity\Actions\DeactivateUser;
use App\Modules\Identity\Models\CompanyUser;
use App\Modules\Identity\Models\User;
use App\Modules\Workforce\Queries\TechnicianLookup;
use App\Modules\Workforce\Support\TechnicianProfiles;
use App\Support\Http\ProblemException;
use Illuminate\Support\Facades\DB;

/**
 * Archives a technician (US-TEC-03, BR-TEC-03): a soft delete of the profile that implies deactivating it, with the same
 * rules and the same 409 and list of orders; the history of assignments stays (BR-TEC-04). A user with the role `technician` loses
 * the login (the link is deactivated); any other role keeps it. Locks: the link, then the profile. No restoration in the MVP, and the unique index keeps the archived profile as the one profile of the user.
 */
final class ArchiveTechnician
{
    public function __construct(
        private readonly TechnicianLookup $technicians,
        private readonly DeactivateUser $deactivateUser,
        private readonly TechnicianProfiles $profiles,
        private readonly RecordAuditEvent $audit,
    ) {}

    /** @throws ProblemException 404, 409 `technician_archived` or `technician_has_active_orders`; 403 from the role hierarchy */
    public function handle(User $actor, string $technicianId): void
    {
        DB::transaction(function () use ($actor, $technicianId): void {
            $technician = $this->technicians->lockActiveWithLink($technicianId);

            $this->profiles->assertNoActiveOrders($technician->user_id);

            // Only a technician loses the login with the profile: a dispatcher who used to be one keeps his
            $link = CompanyUser::query()->where('user_id', $technician->user_id)->first();
            if ($link !== null && $link->status === 'active' && $link->role_key === 'technician') {
                $this->deactivateUser->handle($actor, $technician->user_id);
            }
            $this->profiles->deactivateProfile($technician->user_id);

            $technician->forceFill(['is_active' => false])->save();
            $technician->delete();
            $this->audit->handle('technician.archived', (string) $technician->getKey());
        });
    }
}
