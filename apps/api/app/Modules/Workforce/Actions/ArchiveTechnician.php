<?php

namespace App\Modules\Workforce\Actions;

use App\Modules\Audit\Actions\RecordAuditEvent;
use App\Modules\Identity\Actions\DeactivateUser;
use App\Modules\Identity\Models\CompanyUser;
use App\Modules\Identity\Models\User;
use App\Modules\Workforce\Contracts\TechnicianOrderGuard;
use App\Modules\Workforce\Queries\TechnicianLookup;
use App\Modules\Workforce\Support\TechnicianProfiles;
use App\Support\Http\ProblemException;
use Illuminate\Support\Facades\DB;

/**
 * Archives a technician (US-TEC-03, BR-TEC-03): a soft delete of the profile that implies deactivating it, with the same
 * rules and the same 409 and list of orders; the history of assignments stays (BR-TEC-04). The user loses the login (the link is
 * deactivated). No restoration in the MVP, and the unique index keeps the archived profile as the one profile of the user.
 */
final class ArchiveTechnician
{
    public function __construct(
        private readonly TechnicianLookup $technicians,
        private readonly TechnicianOrderGuard $orders,
        private readonly DeactivateUser $deactivateUser,
        private readonly TechnicianProfiles $profiles,
        private readonly RecordAuditEvent $audit,
    ) {}

    /** @throws ProblemException 404, 409 `technician_archived` or `technician_has_active_orders`; 403 from the role hierarchy */
    public function handle(User $actor, string $technicianId): void
    {
        DB::transaction(function () use ($actor, $technicianId): void {
            $technician = $this->technicians->lockActive($technicianId);

            $blocking = $this->orders->blocking((string) $technician->getKey());
            if ($blocking['total'] > 0) {
                throw new ProblemException('technician_has_active_orders', ['blocking_orders' => $blocking['orders'], 'blocking_orders_total' => $blocking['total']]);
            }

            $link = CompanyUser::query()->where('user_id', $technician->user_id)->first();
            if ($link !== null && $link->status === 'active') {
                $this->deactivateUser->handle($actor, $technician->user_id);
            }
            $this->profiles->deactivateProfile($technician->user_id);

            $technician->forceFill(['is_active' => false])->save();
            $technician->delete();
            $this->audit->handle('technician.archived', (string) $technician->getKey());
        });
    }
}
