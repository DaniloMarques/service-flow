<?php

namespace App\Modules\Identity\Rbac;

use Illuminate\Support\Facades\DB;

/**
 * Upserts the global permission catalog from the matrix. Idempotent and never deletes (multi-tenancy.md 9.3).
 * Needs a role that can write to permissions: it runs from a migration (sf_owner), not as sf_app.
 */
final class PermissionCatalog
{
    public static function sync(?string $connection = null): void
    {
        DB::connection($connection)->table('permissions')->upsert(
            PermissionMatrix::catalog(),
            ['code'],
            ['module', 'phase', 'description_key'],
        );
    }
}
