<?php

namespace App\Modules\Workforce\Actions;

use App\Modules\Identity\Actions\ReactivateUser;
use App\Modules\Identity\Models\CompanyUser;
use App\Modules\Identity\Models\User;
use App\Modules\Workforce\Models\Technician;
use App\Modules\Workforce\Queries\TechnicianLookup;
use App\Modules\Workforce\Support\TechnicianProfiles;
use App\Support\Http\ProblemException;
use Illuminate\Support\Facades\DB;

/**
 * Reactivates a technician (US-TEC-03, LAC-05): the same action as reactivating the user, which brings the profile back through the
 * lifecycle. An archived profile is not reactivable and an active one is a 409. The event is the user's (`user.reactivated`).
 */
final class ReactivateTechnician
{
    public function __construct(
        private readonly TechnicianLookup $technicians,
        private readonly ReactivateUser $reactivateUser,
        private readonly TechnicianProfiles $profiles,
    ) {}

    /** @throws ProblemException 404 or 409 `technician_archived` or `technician_already_active`; 403 from the role hierarchy */
    public function handle(User $actor, string $technicianId): Technician
    {
        DB::transaction(function () use ($actor, $technicianId): void {
            $technician = $this->technicians->lockActive($technicianId);
            if ($technician->is_active) {
                throw new ProblemException('technician_already_active');
            }

            $link = CompanyUser::query()->where('user_id', $technician->user_id)->first();
            if ($link !== null && $link->status === 'inactive') {
                $this->reactivateUser->handle($actor, $technician->user_id);
            }
            $this->profiles->reactivateProfile($technician->user_id);
        });

        return $this->technicians->get($technicianId);
    }
}
