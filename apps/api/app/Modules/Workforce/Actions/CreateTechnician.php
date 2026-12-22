<?php

namespace App\Modules\Workforce\Actions;

use App\Modules\Audit\Actions\RecordAuditEvent;
use App\Modules\Identity\Models\CompanyUser;
use App\Modules\Workforce\Models\Technician;
use App\Modules\Workforce\Queries\TechnicianLookup;
use App\Modules\Workforce\Support\TechnicianFields;
use App\Modules\Workforce\Support\TechnicianSpecialties;
use App\Support\Http\ProblemException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Creates the profile of a technician (US-TEC-01, BR-TEC-01). The user must be a member of this company with an active link and
 * the role Technician (422 `invalid_reference` on `user_id` for any other, which includes a user of another company: the answer does
 * not say which). One profile per user, archived ones included: a second one is 409 `technician_profile_exists`. The link row is locked
 * in share mode, so a role change at the same moment either comes first (this is a 422) or waits for the profile (and then deactivates
 * it, see ChangeUserRole); two creations for the same user meet the unique index and one is a 409.
 */
final class CreateTechnician
{
    public function __construct(private readonly TechnicianLookup $technicians, private readonly TechnicianSpecialties $specialties, private readonly RecordAuditEvent $audit) {}

    /**
     * @param  array<string, mixed>  $data  the validated body
     *
     * @throws ProblemException 409 `technician_profile_exists`
     * @throws ValidationException `user_id` invalid_reference
     */
    public function handle(array $data): Technician
    {
        $fields = TechnicianFields::normalize($data);
        $userId = (string) $data['user_id'];

        try {
            $id = DB::transaction(function () use ($userId, $fields): string {
                $link = CompanyUser::query()->where('user_id', $userId)->sharedLock()->first();
                if ($link === null) {
                    throw ValidationException::withMessages(['user_id' => ['invalid_reference']]);
                }
                // before the state of the link: an archived profile leaves its user deactivated, and the answer is still "has a profile"
                if ($this->technicians->ofUser($userId) !== null) {
                    throw new ProblemException('technician_profile_exists');
                }
                if ($link->status !== 'active' || $link->role_key !== 'technician') {
                    throw ValidationException::withMessages(['user_id' => ['invalid_reference']]);
                }

                $technician = Technician::query()->create(['user_id' => $userId, 'phone' => $fields['phone'] ?? null, 'is_active' => true]);
                $names = $fields['specialties'] ?? [];
                $this->specialties->replace($technician, $names);

                $this->audit->handle('technician.created', (string) $technician->getKey(), [
                    'user_id' => ['old' => null, 'new' => $userId],
                    ...($technician->phone === null ? [] : ['phone' => ['changed' => true]]),
                    ...($names === [] ? [] : ['specialties' => ['old' => [], 'new' => $names]]),
                ]);

                return (string) $technician->getKey();
            });
        } catch (UniqueConstraintViolationException) {
            throw new ProblemException('technician_profile_exists');
        }

        return $this->technicians->get($id);
    }
}
