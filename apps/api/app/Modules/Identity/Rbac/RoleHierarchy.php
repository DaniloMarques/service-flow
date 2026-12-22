<?php

namespace App\Modules\Identity\Rbac;

/**
 * Who may manage whom (BR-USR-03, BR-PER-10, BR-TEN-12). The Owner manages Administrator, Dispatcher and Technician; the
 * Administrator only Dispatcher and Technician; nobody manages the Owner, and the Owner role is never assigned or invited
 * (there is one per company). The same list says which roles a person may give: managing and assigning go together.
 */
final class RoleHierarchy
{
    /** Roles an invitation or a role change may carry (`customer` arrives with the portal in a future version). */
    public const ASSIGNABLE = ['administrator', 'dispatcher', 'technician'];

    /** @return list<string> */
    public static function manageable(?string $actorRole): array
    {
        return match ($actorRole) {
            'owner' => self::ASSIGNABLE,
            'administrator' => ['dispatcher', 'technician'],
            default => [],
        };
    }

    public static function canManage(?string $actorRole, string $targetRole): bool
    {
        return in_array($targetRole, self::manageable($actorRole), true);
    }
}
