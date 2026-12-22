<?php

namespace App\Modules\Catalog\Support;

/** The plain fields of a category or a service after validation: names and texts trimmed (an empty text is null), the price as a decimal string. */
final class CatalogFields
{
    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed> only the keys that were sent: name, sort_order, is_active
     */
    public static function category(array $data): array
    {
        $fields = [];

        if (array_key_exists('name', $data)) {
            $fields['name'] = trim((string) $data['name']);
        }
        if (array_key_exists('sort_order', $data)) {
            $fields['sort_order'] = (int) $data['sort_order'];
        }
        if (array_key_exists('is_active', $data)) {
            $fields['is_active'] = (bool) $data['is_active'];
        }

        return $fields;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed> only the keys that were sent (the category is the Action's business)
     */
    public static function service(array $data): array
    {
        $fields = [];

        if (array_key_exists('name', $data)) {
            $fields['name'] = trim((string) $data['name']);
        }
        foreach (['description', 'instructions'] as $text) {
            if (array_key_exists($text, $data)) {
                $value = is_string($data[$text]) ? trim($data[$text]) : null;
                $fields[$text] = $value === '' ? null : $value;
            }
        }
        if (array_key_exists('estimated_duration_minutes', $data)) {
            $fields['estimated_duration_minutes'] = (int) $data['estimated_duration_minutes'];
        }
        if (array_key_exists('reference_price', $data)) {
            $fields['reference_price'] = is_string($data['reference_price']) && $data['reference_price'] !== '' ? self::price($data['reference_price']) : null;
        }
        if (array_key_exists('is_active', $data)) {
            $fields['is_active'] = (bool) $data['is_active'];
        }

        return $fields;
    }

    /** "180" and "180.5" become "180.00" and "180.50": the shape the contract answers with. */
    public static function price(string $value): string
    {
        [$whole, $cents] = array_pad(explode('.', trim($value), 2), 2, '');

        return ltrim($whole, '0') === '' ? '0.'.str_pad($cents, 2, '0') : ltrim($whole, '0').'.'.str_pad($cents, 2, '0');
    }
}
