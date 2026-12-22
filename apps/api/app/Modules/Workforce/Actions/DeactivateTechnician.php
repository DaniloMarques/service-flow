<?php

namespace App\Modules\Workforce\Actions;

use App\Modules\Identity\Actions\DeactivateUser;
use App\Modules\Identity\Models\CompanyUser;
use App\Modules\Identity\Models\User;
use App\Modules\Workforce\Models\Technician;
use App\Modules\Workforce\Queries\TechnicianLookup;
use App\Modules\Workforce\Support\TechnicianProfiles;
use App\Support\Http\ProblemException;
use Illuminate\Support\Facades\DB;

/**
 * Deactivates a technician (US-TEC-03, BR-TEC-03, BR-USR-06): the same action as deactivating the user. For a user with the role
 * `technician` and an active link, `DeactivateUser` ends the sessions (the user loses the login), deactivates the link and calls the
 * lifecycle that marks the profile inactive and records `technician.deactivated`. For anyone else only the profile is deactivated:
 * the login is not a technician's to take. The orders are checked in both cases, after the locks (link, then profile).
 * An inactive profile is not assignable. A profile that is already inactive, or archived, is a 409.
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
            $technician = $this->technicians->lockActiveWithLink($technicianId);
            if (! $technician->is_active) {
                throw new ProblemException('technician_already_inactive');
            }

            $this->profiles->assertNoActiveOrders($technician->user_id);

            $link = CompanyUser::query()->where('user_id', $technician->user_id)->first();
            if ($link !== null && $link->status === 'active' && $link->role_key === 'technician') {
                $this->deactivateUser->handle($actor, $technician->user_id);
            }
            // When the link was inactive already, or is not a technician's, there is nothing for DeactivateUser: the profile still has to follow
            $this->profiles->deactivateProfile($technician->user_id);
        });

        return $this->technicians->get($technicianId);
    }
}
