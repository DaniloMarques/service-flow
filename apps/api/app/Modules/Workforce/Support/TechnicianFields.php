<?php

namespace App\Modules\Workforce\Support;

use App\Support\PhoneNumber;

/** The plain fields of a technician after validation: the phone as digits with the country code, the specialties trimmed, in the order sent. */
final class TechnicianFields
{
    /**
     * @param  array<string, mixed>  $data
     * @return array{phone?: string|null, specialties?: list<string>} only the keys that were sent
     */
    public static function normalize(array $data): array
    {
        $fields = [];

        if (array_key_exists('phone', $data)) {
            $fields['phone'] = PhoneNumber::normalize(is_string($data['phone']) ? $data['phone'] : null);
        }
        if (array_key_exists('specialties', $data)) {
            $fields['specialties'] = array_values(array_map(fn (mixed $name): string => trim((string) $name), (array) $data['specialties']));
        }

        return $fields;
    }
}
