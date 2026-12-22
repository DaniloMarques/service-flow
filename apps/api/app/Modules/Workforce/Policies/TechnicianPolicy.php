<?php

namespace App\Modules\Workforce\Policies;

use App\Modules\Identity\Models\User;
use App\Modules\Identity\Rbac\PermissionChecker;
use App\Modules\Workforce\Models\Technician;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Gate;

/**
 * What a user may do with a technician profile of the active company (BR-PER-04, BR-PER-09). The route permission is the first check;
 * this is the second one, on the profile that was found. Viewing follows the scope of `technicians.view`: `all` (Owner, Administrator,
 * Dispatcher) or `own` (the Technician, only the profile of his own user). Changing, deactivating and archiving are `technicians.manage`.
 */
final class TechnicianPolicy
{
    public function __construct(private readonly PermissionChecker $permissions) {}

    public function view(Authenticatable $user, Technician $technician): bool
    {
        if (! $user instanceof User) {
            return false;
        }

        return match ($this->permissions->scope($user, 'technicians.view')) {
            'all' => true,
            'own' => $technician->user_id === (string) $user->getKey(),
            default => false,
        };
    }

    public function manage(Authenticatable $user, Technician $technician): bool
    {
        return Gate::forUser($user)->allows('technicians.manage');
    }
}
