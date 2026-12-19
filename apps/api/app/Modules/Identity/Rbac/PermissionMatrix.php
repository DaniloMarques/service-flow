<?php

namespace App\Modules\Identity\Rbac;

/**
 * Reader of the versioned permission matrix in config/rbac.php (BR-PER-03).
 */
final class PermissionMatrix
{
    /**
     * @return list<string>
     */
    public static function roles(): array
    {
        /** @var list<string> */
        return config('rbac.roles');
    }

    /**
     * @return list<string>
     */
    public static function codes(): array
    {
        return array_keys(self::rows());
    }

    public static function has(string $code): bool
    {
        return array_key_exists($code, self::rows());
    }

    /**
     * Catalog rows for the global permissions table.
     *
     * @return list<array{code: string, module: string, phase: string, description_key: string}>
     */
    public static function catalog(): array
    {
        $rows = [];
        foreach (self::rows() as $code => [$module, $phase]) {
            $rows[] = ['code' => $code, 'module' => $module, 'phase' => $phase, 'description_key' => 'permissions.'.$code];
        }

        return $rows;
    }

    /**
     * Grants of a role that are in force at the given phase: permission code => scope (BR-PER-11).
     *
     * @return array<string, string>
     */
    public static function grantsFor(string $roleKey, ?string $phase = null): array
    {
        $phase ??= (string) config('serviceflow.rbac_phase');
        $index = array_search($roleKey, self::roles(), true);
        if ($index === false) {
            return [];
        }

        $grants = [];
        foreach (self::rows() as $code => [, $permissionPhase, $cells]) {
            $cell = $cells[$index];
            if ($cell === null) {
                continue;
            }

            [$scope, $from] = is_array($cell) ? $cell : [$cell, $permissionPhase];
            if ($permissionPhase <= $phase && $from <= $phase) {
                $grants[$code] = $scope;
            }
        }

        return $grants;
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: list<string|array{0: string, 1: string}|null>}>
     */
    private static function rows(): array
    {
        /** @var array<string, array{0: string, 1: string, 2: list<string|array{0: string, 1: string}|null>}> */
        return config('rbac.permissions');
    }
}
