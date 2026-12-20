<?php

namespace Tests\Stack;

use PDO;

/**
 * Removes what a stack test created in the development database (a company registered through the API and its owner),
 * so that the tests leave nothing behind. The audit rows go first, as sf_maintenance (the only role the append-only
 * trigger lets delete them); the rest goes as sf_owner inside the tenant, because row level security also applies to it.
 * The credentials come from the explicit test path (docker run --env-file .env in the Makefile), never from the api service.
 */
final class StackAccounts
{
    /** @var list<array{email: string, company_id: string}> */
    private static array $registered = [];

    /** @param  array{email: string, company_id: string}  $account */
    public static function remember(array $account): void
    {
        self::$registered[] = $account;
    }

    public static function forgetRegistered(): void
    {
        foreach (array_splice(self::$registered, 0) as $account) {
            self::forget($account);
        }
    }

    /** @param  array{email: string, company_id: string}  $account */
    public static function forget(array $account): void
    {
        $companyId = $account['company_id'];
        if ($companyId === '') {
            return;
        }

        $maintenance = self::pdo((string) getenv('DB_MAINTENANCE_USERNAME'), (string) getenv('DB_MAINTENANCE_PASSWORD'));
        foreach (['audit_log_client_data', 'audit_logs'] as $table) {
            $maintenance->prepare("DELETE FROM $table WHERE company_id = ?")->execute([$companyId]);
        }

        $owner = self::pdo((string) getenv('DB_OWNER_USERNAME'), (string) getenv('DB_OWNER_PASSWORD'));
        $owner->beginTransaction();
        $owner->prepare("select set_config('app.company_id', ?, true)")->execute([$companyId]);
        foreach (['role_permissions', 'company_user', 'roles', 'company_counters'] as $table) {
            $owner->prepare("DELETE FROM $table WHERE company_id = ?")->execute([$companyId]);
        }
        $owner->prepare('DELETE FROM companies WHERE id = ?')->execute([$companyId]);
        $owner->prepare('DELETE FROM users WHERE email = ?')->execute([$account['email']]);
        $owner->commit();
    }

    private static function pdo(string $user, string $password): PDO
    {
        $dsn = 'pgsql:host='.getenv('DB_HOST').';port='.getenv('DB_PORT').';dbname='.getenv('DB_DATABASE');

        return new PDO($dsn, $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    }
}
