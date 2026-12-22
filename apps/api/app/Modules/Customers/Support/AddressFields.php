<?php

namespace App\Modules\Customers\Support;

/** The fields of an address after validation (BR-CUS-08): text trimmed, the CEP as eight digits, the country `BR` by default. */
final class AddressFields
{
    private const TEXT = ['label', 'street', 'number', 'complement', 'district', 'city', 'access_notes'];

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed> the keys that were sent (country defaults to BR on creation)
     */
    public static function normalize(array $data, bool $creating): array
    {
        $fields = [];

        foreach (self::TEXT as $name) {
            if (array_key_exists($name, $data)) {
                $value = is_string($data[$name]) ? trim($data[$name]) : null;
                $fields[$name] = $value === '' ? null : $value;
            }
        }
        if (array_key_exists('state', $data)) {
            $fields['state'] = (string) $data['state'];
        }
        if (array_key_exists('postal_code', $data)) {
            $fields['postal_code'] = (string) preg_replace('/\D/', '', (string) $data['postal_code']);
        }
        if (array_key_exists('country', $data)) {
            $fields['country'] = (string) $data['country'];
        } elseif ($creating) {
            $fields['country'] = 'BR';
        }

        return $fields;
    }
}
