<?php

namespace App\Modules\Workforce\Support;

use App\Modules\Workforce\Models\Technician;
use App\Modules\Workforce\Models\TechnicianSpecialty;

/** The simple specialty list of a profile (BR-TEC-02): written as a whole, in the order given, replacing what was there. */
final class TechnicianSpecialties
{
    /**
     * @param  list<string>  $names
     * @return bool whether the list changed
     */
    public function replace(Technician $technician, array $names): bool
    {
        $current = TechnicianSpecialty::query()->where('technician_id', $technician->getKey())->orderBy('id')->pluck('name')->all();
        if ($current === $names) {
            return false;
        }

        TechnicianSpecialty::query()->where('technician_id', $technician->getKey())->delete();
        foreach ($names as $name) {
            // One insert each: the id (UUID v7) then grows in the order of the list
            TechnicianSpecialty::query()->create(['technician_id' => $technician->getKey(), 'name' => $name]);
        }

        return true;
    }

    /** @return list<string> */
    public function of(Technician $technician): array
    {
        return TechnicianSpecialty::query()->where('technician_id', $technician->getKey())->orderBy('id')->pluck('name')->all();
    }
}
