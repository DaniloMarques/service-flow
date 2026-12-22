<?php

namespace App\Modules\Customers\Support;

/** The fields of a piece of equipment after validation (BR-CUS-10): text trimmed, an empty serial number is no serial number. */
final class AssetFields
{
    private const TEXT = ['asset_type', 'brand', 'model', 'serial_number', 'notes'];

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed> the keys that were sent
     */
    public static function normalize(array $data): array
    {
        $fields = [];

        foreach (self::TEXT as $name) {
            if (array_key_exists($name, $data)) {
                $value = is_string($data[$name]) ? trim($data[$name]) : null;
                $fields[$name] = $value === '' ? null : $value;
            }
        }
        foreach (['installed_on', 'installation_address_id'] as $name) {
            if (array_key_exists($name, $data)) {
                $fields[$name] = $data[$name] === null || $data[$name] === '' ? null : (string) $data[$name];
            }
        }
        if (isset($fields['installation_address_id'])) {
            $fields['installation_address_id'] = strtolower($fields['installation_address_id']);
        }

        return $fields;
    }
}
