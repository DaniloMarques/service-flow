<?php

namespace App\Modules\Workforce\Actions;

use App\Modules\Audit\Actions\RecordAuditEvent;
use App\Modules\Workforce\Models\Technician;
use App\Modules\Workforce\Queries\TechnicianLookup;
use App\Modules\Workforce\Support\TechnicianFields;
use App\Modules\Workforce\Support\TechnicianSpecialties;
use App\Support\Http\ProblemException;
use Illuminate\Support\Facades\DB;

/**
 * Edits the phone and the specialties of a profile (US-TEC-02, BR-TEC-02). The list sent replaces the list; the name is the user's and
 * is not editable here. An archived profile is not editable (409 `technician_archived`); an inactive one is. The event says which
 * fields moved: the phone only that it changed (it is personal data), the specialties as they were and as they are now.
 */
final class UpdateTechnician
{
    public function __construct(private readonly TechnicianLookup $technicians, private readonly TechnicianSpecialties $specialties, private readonly RecordAuditEvent $audit) {}

    /**
     * @param  array<string, mixed>  $data  the validated body (only the fields that were sent)
     *
     * @throws ProblemException 404 or 409 `technician_archived`
     */
    public function handle(string $technicianId, array $data): Technician
    {
        $fields = TechnicianFields::normalize($data);

        DB::transaction(function () use ($technicianId, $fields): void {
            $technician = $this->technicians->lockActive($technicianId);
            $changes = [];

            if (array_key_exists('phone', $fields) && $fields['phone'] !== $technician->phone) {
                $technician->forceFill(['phone' => $fields['phone']])->save();
                $changes['phone'] = ['changed' => true];
            }
            if (array_key_exists('specialties', $fields)) {
                $before = $this->specialties->of($technician);
                if ($this->specialties->replace($technician, $fields['specialties'])) {
                    $changes['specialties'] = ['old' => $before, 'new' => $fields['specialties']];
                }
            }

            if ($changes !== []) {
                $technician->touch();
                $this->audit->handle('technician.updated', (string) $technician->getKey(), $changes);
            }
        });

        return $this->technicians->get($technicianId);
    }
}
