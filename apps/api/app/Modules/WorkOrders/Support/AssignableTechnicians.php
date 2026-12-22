<?php

namespace App\Modules\WorkOrders\Support;

use App\Modules\Identity\Models\CompanyUser;
use App\Modules\Workforce\Models\Technician;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Who an order may be given to (BR-WO-20, BR-TEC-03, AC-TEC-03-02): the technician profile that `assign` and `reassign` name. Taken INSIDE the
 * transaction of the action, after the order is locked, in the order of the global lock order (link, then profile), and only then are the four
 * conditions read, so a deactivation, an archive or a change of role that commits before is seen and one that starts after waits and then sees
 * the order that was given (it counts it as active and refuses, `409 technician_has_active_orders`):
 *
 *  1. the profile exists in the company and is not archived;
 *  2. the profile is active;
 *  3. the link of its user is active (a deactivated user has no login, even if a profile stayed active);
 *  4. the role of the link is `technician` (the database does not guarantee it, a Dispatcher who used to be one keeps an old profile).
 *
 * A profile that does not exist, or is of another company, is `invalid_reference`; one that exists and cannot be used is `reference_inactive`,
 * both 422 on `technician_id`.
 */
final class AssignableTechnicians
{
    /** @throws ValidationException 422 on `$field` */
    public function lock(string $technicianId, string $field = 'technician_id'): Technician
    {
        $known = Str::isUuid($technicianId) ? Technician::withTrashed()->whereKey($technicianId)->first() : null;
        if ($known === null) {
            throw ValidationException::withMessages([$field => ['invalid_reference']]);
        }

        // Link first, profile second. The user of a profile never changes, so the plain read above found the right link.
        $link = CompanyUser::query()->where('user_id', $known->user_id)->lockForUpdate()->first();
        $profile = Technician::withTrashed()->whereKey($technicianId)->lockForUpdate()->first();

        $usable = $profile !== null && ! $profile->trashed() && $profile->is_active
            && $link !== null && $link->status === 'active' && $link->role_key === 'technician';

        return $usable ? $profile : throw ValidationException::withMessages([$field => ['reference_inactive']]);
    }
}
