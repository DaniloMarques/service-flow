<?php

namespace App\Modules\WorkOrders\Support;

/**
 * Which field of an order may be edited in which status (BR-WO-30, E03, US-WO-06): the customer only while `open`; the address, contact,
 * equipment and service until the visit is scheduled; the description, priority and deadline until the work is done (`completed` and
 * after are closed to every field, and `closed` and `cancelled` are locked as a whole, BR-WO-31). Anything else (status, technician,
 * `scheduled_at`, duration, number, source, authorship) is not an editable field at all and the request refuses it before it gets here.
 */
final class EditableFields
{
    /** field => the statuses in which it may change */
    private const RULES = [
        'customer_id' => ['open'],
        'address_id' => ['open', 'assigned', 'scheduled'],
        'contact_id' => ['open', 'assigned', 'scheduled'],
        'asset_id' => ['open', 'assigned', 'scheduled'],
        'service_id' => ['open', 'assigned', 'scheduled'],
        'description' => ['open', 'assigned', 'scheduled', 'in_progress', 'waiting'],
        'priority' => ['open', 'assigned', 'scheduled', 'in_progress', 'waiting'],
        'due_at' => ['open', 'assigned', 'scheduled', 'in_progress', 'waiting'],
    ];

    /** @return list<string> */
    public static function fields(): array
    {
        return array_keys(self::RULES);
    }

    public static function allows(string $field, string $status): bool
    {
        return in_array($status, self::RULES[$field] ?? [], true);
    }

    /**
     * The fields among those that are being changed which the status does not allow, in the order of the table.
     *
     * @param  list<string>  $changed
     * @return list<string>
     */
    public static function refused(string $status, array $changed): array
    {
        return array_values(array_filter(self::fields(), fn (string $field): bool => in_array($field, $changed, true) && ! self::allows($field, $status)));
    }

    /** Whether any field of the order may still be edited: the "edit" action of the interface. */
    public static function anyAllowed(string $status): bool
    {
        foreach (self::fields() as $field) {
            if (self::allows($field, $status)) {
                return true;
            }
        }

        return false;
    }
}
