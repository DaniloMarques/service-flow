<?php

namespace App\Modules\Audit;

use InvalidArgumentException;

/**
 * The closed catalog of audit events of the MVP (data-model.md 6.3) and the rules that keep sensitive values out of
 * them (6.5, BR-AUD-04, BR-SEC-04). Authentication events are not here on purpose: they go to the structured logs
 * only. A new event is a new line of EVENTS, reviewed together with the code that records it.
 */
final class AuditCatalog
{
    /** entity_type => events; the event_type stored is "<entity_type>.<event>". */
    private const EVENTS = [
        'work_order' => [
            'created', 'assigned', 'reassigned', 'unassigned', 'scheduled', 'rescheduled', 'unscheduled', 'field_updated',
            'priority_changed', 'due_at_changed', 'result_updated', 'reopened',
            'comment_added', 'attachment_added', 'attachment_removed', 'material_added', 'material_updated', 'material_removed',
        ],
        'customer' => ['created', 'updated', 'archived'],
        'company' => ['settings_updated'],
        'user' => ['role_changed', 'deactivated', 'reactivated'],
        'invitation' => ['created', 'resent', 'accepted', 'revoked'],
        'technician' => ['created', 'updated', 'deactivated', 'archived'],
        'service' => ['created', 'updated', 'archived'],
    ];

    /** Fields that never appear with their value in `changes`: only `{"changed": true}` (6.5). */
    private const SENSITIVE = [
        'password', 'password_confirmation', 'current_password', 'remember_token', 'token', 'token_hash', 'secret',
        'document', 'document_hash', 'document_encrypted', 'cpf', 'cnpj',
        'email', 'phone', 'whatsapp', 'internal_notes',
    ];

    /** Financial fields: allowed only in `restricted_changes`, which the API returns to `finance.view` alone (BR-AUD-05). */
    private const FINANCIAL = ['unit_cost', 'line_cost', 'reference_price'];

    /** @return array<string, list<string>> */
    public static function events(): array
    {
        return self::EVENTS;
    }

    /** @return list<string> */
    public static function sensitiveFields(): array
    {
        return self::SENSITIVE;
    }

    /** @return list<string> */
    public static function financialFields(): array
    {
        return self::FINANCIAL;
    }

    public static function isKnown(string $eventType): bool
    {
        [$entity, $event] = array_pad(explode('.', $eventType, 2), 2, '');

        return in_array($event, self::EVENTS[$entity] ?? [], true);
    }

    public static function entityType(string $eventType): string
    {
        if (! self::isKnown($eventType)) {
            throw new InvalidArgumentException("Audit event [$eventType] is not in the catalog.");
        }

        return explode('.', $eventType, 2)[0];
    }

    public static function isSensitive(string $field): bool
    {
        return in_array($field, self::SENSITIVE, true)
            || preg_match('/(^|_)(password|token|secret)(_|$)/', $field) === 1
            || str_starts_with($field, 'document');
    }
}
