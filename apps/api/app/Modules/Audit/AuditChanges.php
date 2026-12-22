<?php

namespace App\Modules\Audit;

use InvalidArgumentException;

/**
 * Builds the `changes` and `restricted_changes` maps of an audit event (data-model.md 6.5): `field => {old, new}`,
 * with sensitive fields reduced to `{"changed": true}` and financial fields kept apart.
 */
final class AuditChanges
{
    /**
     * Only the fields that differ, from the attribute maps before and after the change.
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $after
     * @param  list<string>  $fields  the fields of the entity that are audited
     * @return array<string, array{old: mixed, new: mixed}>
     */
    public static function between(array $before, array $after, array $fields): array
    {
        $changes = [];

        foreach ($fields as $field) {
            $old = $before[$field] ?? null;
            $new = $after[$field] ?? null;

            if ($old !== $new) {
                $changes[$field] = ['old' => $old, 'new' => $new];
            }
        }

        return $changes;
    }

    /**
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    public static function redact(array $changes): array
    {
        $safe = [];

        foreach ($changes as $field => $change) {
            if (in_array($field, AuditCatalog::financialFields(), true)) {
                throw new InvalidArgumentException("Financial field [$field] belongs in restricted_changes.");
            }

            $safe[$field] = AuditCatalog::isSensitive((string) $field) ? ['changed' => true] : $change;
        }

        return $safe;
    }

    /**
     * @param  array<string, mixed>  $restricted
     * @return array<string, mixed>
     */
    public static function restricted(array $restricted): array
    {
        foreach (array_keys($restricted) as $field) {
            if (! in_array($field, AuditCatalog::financialFields(), true)) {
                throw new InvalidArgumentException("Field [$field] is not financial and cannot go in restricted_changes.");
            }
        }

        return $restricted;
    }
}
