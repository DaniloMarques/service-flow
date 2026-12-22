<?php

namespace App\Modules\Workforce\Queries;

use App\Modules\Identity\Models\CompanyUser;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Rbac\PermissionChecker;
use App\Modules\Workforce\Models\Technician;
use App\Support\Http\ProblemException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * Finds a technician profile of the active company with the name of the user (the join is the one way `users` is read for a list,
 * multi-tenancy.md 3.4). The tenant scope fixes the company, so another company's id is a plain 404 (BR-TEN-04); a Technician, whose
 * scope of `technicians.view` is `own`, finds only the profile of his own user, so any other profile is a 404 too (US-TEC-04, BR-PER-04).
 * An archived profile is still readable but cannot be changed (409 `technician_archived`).
 */
final class TechnicianLookup
{
    public function __construct(private readonly PermissionChecker $permissions) {}

    /** @return Builder<Technician> the profiles with `technician_name` and the specialties, archived ones included */
    public function base(): Builder
    {
        return Technician::withTrashed()
            ->join('users', 'users.id', '=', 'technicians.user_id')
            ->select('technicians.*', 'users.name as technician_name')
            ->with('specialties');
    }

    /** The id of the user whose profile is the only one the actor may see, or null when the actor sees all (scope `all`). */
    public function ownUserId(User $actor): ?string
    {
        return $this->permissions->scope($actor, 'technicians.view') === 'own' ? (string) $actor->getKey() : null;
    }

    /** @throws ProblemException 404 when the id is malformed, unknown, of another company, or (scope `own`) of another user */
    public function find(string $technicianId, User $actor): Technician
    {
        return $this->load($technicianId, $this->ownUserId($actor), lock: false);
    }

    /** The profile with its name, whoever asks (for what an Action has just written). @throws ProblemException 404 */
    public function get(string $technicianId): Technician
    {
        return $this->load($technicianId, null, lock: false);
    }

    /**
     * Locks the row of a profile in any state (inside a transaction). Used by the changes, which are `technicians.manage` and so never `own`.
     *
     * @throws ProblemException 404
     */
    public function lock(string $technicianId): Technician
    {
        return $this->load($technicianId, null, lock: true);
    }

    /** @throws ProblemException 404, 409 `technician_archived` */
    public function lockActive(string $technicianId): Technician
    {
        $technician = $this->lock($technicianId);

        return $technician->trashed() ? throw new ProblemException('technician_archived') : $technician;
    }

    /**
     * `lockActive` in the order of locks of every action that changes a member and his profile: the link of the user first,
     * then the profile. The user of a profile never changes, so the link is found with a plain read of the profile.
     *
     * @throws ProblemException 404, 409 `technician_archived`
     */
    public function lockActiveWithLink(string $technicianId): Technician
    {
        $userId = $this->get($technicianId)->user_id;
        CompanyUser::query()->where('user_id', $userId)->lockForUpdate()->first();

        return $this->lockActive($technicianId);
    }

    /** The profile of a user of the company, archived included; null when there is none. */
    public function ofUser(string $userId): ?Technician
    {
        return Technician::withTrashed()->where('user_id', $userId)->first();
    }

    private function load(string $technicianId, ?string $ownUserId, bool $lock): Technician
    {
        if (! Str::isUuid($technicianId)) {
            throw new ProblemException('not_found');
        }

        $query = $this->base()->where('technicians.id', $technicianId);
        if ($ownUserId !== null) {
            $query->where('technicians.user_id', $ownUserId);
        }

        // `FOR UPDATE` cannot lock the joined `users` row of an outer join, but it may of an inner one: lock the profile only
        return ($lock ? $query->lock('for update of technicians') : $query)->first() ?? throw new ProblemException('not_found');
    }
}
