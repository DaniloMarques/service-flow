<?php

namespace App\Support\Database;

use Illuminate\Support\Facades\DB;

/**
 * Migration helpers for row level security and privileges (multi-tenancy.md 4 and 9.1).
 * Migrations run as sf_owner; the runtime role sf_app only receives the grants listed here.
 */
final class Rls
{
    public const TENANT_EXPRESSION = "nullif(current_setting('app.company_id', true), '')::uuid";

    public const USER_EXPRESSION = "nullif(current_setting('app.user_id', true), '')::uuid";

    /**
     * Enables and forces RLS with the standard policy: column = tenant of the session (USING and WITH CHECK).
     */
    public static function tenantPolicy(string $table, string $column = 'company_id'): void
    {
        $expression = "$column = ".self::TENANT_EXPRESSION;

        self::enable($table);
        DB::statement("CREATE POLICY tenant_isolation ON $table USING ($expression) WITH CHECK ($expression)");
    }

    /**
     * Enables and forces RLS with a custom policy.
     */
    public static function customPolicy(string $table, string $using, string $withCheck): void
    {
        self::enable($table);
        DB::statement("CREATE POLICY tenant_isolation ON $table USING ($using) WITH CHECK ($withCheck)");
    }

    /**
     * @param  list<string>  $privileges  for example ['SELECT', 'INSERT']
     */
    public static function grantToApp(string $table, array $privileges): void
    {
        DB::statement('GRANT '.implode(', ', $privileges)." ON $table TO sf_app");
    }

    private static function enable(string $table): void
    {
        DB::statement("ALTER TABLE $table ENABLE ROW LEVEL SECURITY");
        DB::statement("ALTER TABLE $table FORCE ROW LEVEL SECURITY");
    }
}
