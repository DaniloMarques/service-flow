<?php

namespace App\Modules\Catalog\Support;

/**
 * The audit of a service (data-model.md 6.3 and 6.5): the plain fields show old and new, the two long texts only say they changed, and
 * the reference price, which is financial, goes to `restricted_changes` (only `finance.view` reads that column back, BR-AUD-05).
 */
final class ServiceAudit
{
    private const PLAIN = ['category_id', 'name', 'estimated_duration_minutes', 'is_active'];

    private const TEXTS = ['description', 'instructions'];

    /**
     * @param  array<string, mixed>  $before  field => value ([] for a new service)
     * @param  array<string, mixed>  $after
     * @return array{changes: array<string, array<string, mixed>>, restricted: array<string, array<string, mixed>>}
     */
    public static function diff(array $before, array $after): array
    {
        $changes = [];
        $restricted = [];

        foreach (self::PLAIN as $field) {
            if (($before[$field] ?? null) !== ($after[$field] ?? null)) {
                $changes[$field] = ['old' => $before[$field] ?? null, 'new' => $after[$field] ?? null];
            }
        }
        foreach (self::TEXTS as $field) {
            if (($before[$field] ?? null) !== ($after[$field] ?? null)) {
                $changes[$field] = ['changed' => true];
            }
        }
        if (($before['reference_price'] ?? null) !== ($after['reference_price'] ?? null)) {
            $restricted['reference_price'] = ['old' => $before['reference_price'] ?? null, 'new' => $after['reference_price'] ?? null];
        }

        return ['changes' => $changes, 'restricted' => $restricted];
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    public static function snapshot(array $attributes): array
    {
        return array_intersect_key($attributes, array_flip([...self::PLAIN, ...self::TEXTS, 'reference_price']));
    }
}
