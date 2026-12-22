<?php

namespace App\Modules\WorkOrders\Support;

/**
 * The audit of a material (data-model.md 6.3, 7.23, BR-AUD-05): the plain fields show old and new in `changes`; the cost (`unit_cost` and the
 * `line_cost` that follows it) is financial and goes only to `restricted_changes`, which the timeline gives back to `finance.view` alone. Both
 * sides are the columns as the database holds them, so `0.500` and `0.5` are not a change.
 */
final class MaterialAudit
{
    private const PLAIN = ['description', 'quantity', 'unit'];

    private const FINANCIAL = ['unit_cost', 'line_cost'];

    /**
     * @param  array<string, string|null>  $before  empty for a new material
     * @param  array<string, string|null>  $after  empty for a removed one
     * @return array{0: array<string, array{old: mixed, new: mixed}>, 1: array<string, array{old: mixed, new: mixed}>}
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
        foreach (self::FINANCIAL as $field) {
            if (($before[$field] ?? null) !== ($after[$field] ?? null)) {
                $restricted[$field] = ['old' => $before[$field] ?? null, 'new' => $after[$field] ?? null];
            }
        }

        return [$changes, $restricted];
    }
}
