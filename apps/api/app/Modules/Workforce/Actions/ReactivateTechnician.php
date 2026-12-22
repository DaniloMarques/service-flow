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
 * lifecycle. An archived profile is not reactivable, an active one is a 409, and so is the profile of a user who is not a technician any more. The event is the user's (`user.reactivated`).
 */
final class ReactivateTechnician
{
    public function __construct(
        private readonly TechnicianLookup $technicians,
        private readonly ReactivateUser $reactivateUser,
        private readonly TechnicianProfiles $profiles,
    ) {}

    /** @throws ProblemException 404 or 409 `technician_archived`, `technician_already_active` or `technician_role_mismatch`; 403 from the role hierarchy */
    public function handle(User $actor, string $technicianId): Technician
    {
        DB::transaction(function () use ($actor, $technicianId): void {
            $technician = $this->technicians->lockActiveWithLink($technicianId);
            if ($technician->is_active) {
                throw new ProblemException('technician_already_active');
            }

            // An active profile belongs to a user with the role `technician` (BR-TEC-01): the user of this one is something else now
            $link = CompanyUser::query()->where('user_id', $technician->user_id)->first();
            if ($link === null || $link->role_key !== 'technician') {
                throw new ProblemException('technician_role_mismatch');
            }

            if ($link->status === 'inactive') {
                $this->reactivateUser->handle($actor, $technician->user_id);
            } else {
                $this->profiles->reactivateProfile($technician->user_id);
            }
        });

        return $this->technicians->get($technicianId);
    }
}
