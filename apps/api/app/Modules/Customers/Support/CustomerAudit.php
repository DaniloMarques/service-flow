<?php

namespace App\Modules\Customers\Support;

/**
 * The `changes` of the customer events (data-model.md 6.3 and 6.5, BR-AUD-04): which fields moved, never what they held. The
 * type is not personal data and shows old and new; the name, e-mail, phone, notes and document only say `changed`. The
 * parts (contacts, addresses, equipment) are one entry with the action, the id and the names of the fields.
 */
final class CustomerAudit
{
    /**
     * @param  array<string, mixed>  $before  field => value (the document as its blind hash, which is enough to know it changed)
     * @param  array<string, mixed>  $after
     * @return array<string, array<string, mixed>>
     */
    public static function fields(array $before, array $after): array
    {
        $changes = [];

        foreach (['type', 'name', 'trade_name', 'document', 'email', 'phone', 'internal_notes'] as $field) {
            if (($before[$field] ?? null) === ($after[$field] ?? null)) {
                continue;
            }
            $changes[$field] = $field === 'type' ? ['old' => $before[$field] ?? null, 'new' => $after[$field] ?? null] : ['changed' => true];
        }

        return $changes;
    }

    /**
     * @param  'contacts'|'addresses'|'assets'  $part
     * @param  'created'|'updated'|'archived'|'removed'  $action
     * @param  list<string>  $fields
     * @return array<string, array<string, mixed>>
     */
    public static function part(string $part, string $action, string $id, array $fields = []): array
    {
        return [$part => ['changed' => true, 'action' => $action, 'id' => $id, 'fields' => $fields]];
    }
}
