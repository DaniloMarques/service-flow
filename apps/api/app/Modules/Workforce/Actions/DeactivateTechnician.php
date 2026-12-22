<?php

namespace App\Modules\Workforce\Actions;

use App\Modules\Identity\Actions\DeactivateUser;
use App\Modules\Identity\Models\User;
use App\Modules\Workforce\Models\Technician;
use App\Modules\Workforce\Queries\TechnicianLookup;
use App\Modules\Workforce\Support\TechnicianProfiles;
use App\Support\Http\ProblemException;
use Illuminate\Support\Facades\DB;

/**
 * Deactivates a technician (US-TEC-03, BR-TEC-03, BR-USR-06): the same action as deactivating the user. `DeactivateUser` refuses
 * with the 409 and the list of the active orders, ends the sessions (the user loses the login), deactivates the link and calls the
 * lifecycle that marks the profile inactive and records `technician.deactivated`. An inactive profile is not assignable. A profile
 * that is already inactive, or archived, is a 409.
 */
final class DeactivateTechnician
{
    public function __construct(
        private readonly TechnicianLookup $technicians,
        private readonly DeactivateUser $deactivateUser,
        private readonly TechnicianProfiles $profiles,
    ) {}

    /** @throws ProblemException 404, 409 `technician_archived`, `technician_already_inactive` or `technician_has_active_orders`; 403 from the role hierarchy */
    public function handle(User $actor, string $technicianId): Technician
    {
        DB::transaction(function () use ($actor, $technicianId): void {
            $technician = $this->technicians->lockActive($technicianId);
            if (! $technician->is_active) {
                throw new ProblemException('technician_already_inactive');
            }

            $this->deactivateUser->handle($actor, $technician->user_id);
            // When the link was inactive already, DeactivateUser has nothing to do: the profile still has to follow
            $this->profiles->deactivateProfile($technician->user_id);
        });

        return $this->technicians->get($technicianId);
    }
}
