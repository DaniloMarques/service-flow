<?php

namespace Tests\Support;

use Closure;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

final class Sql
{
    /**
     * Runs the statement in a savepoint and returns its SQLSTATE, or null when it succeeded.
     * The savepoint keeps an outer test transaction usable after an expected failure.
     */
    public static function state(Closure $statement, string $connection = 'pgsql'): ?string
    {
        try {
            DB::connection($connection)->transaction($statement);
        } catch (QueryException $e) {
            return (string) $e->getCode();
        }

        return null;
    }

    /**
     * Sets the database session tenant on any connection (owner and maintenance included).
     */
    public static function tenant(string $connection, ?string $companyId, ?string $userId = null): void
    {
        DB::connection($connection)->select(
            'select set_config(?, ?, false), set_config(?, ?, false)',
            ['app.company_id', $companyId ?? '', 'app.user_id', $userId ?? ''],
        );
    }

    /**
     * What the database session currently holds ('' when empty).
     *
     * @return array{company: string, user: string}
     */
    public static function session(string $connection = 'pgsql'): array
    {
        $row = DB::connection($connection)->selectOne("select coalesce(current_setting('app.company_id', true), '') as company, coalesce(current_setting('app.user_id', true), '') as usr");

        return ['company' => $row->company, 'user' => $row->usr];
    }
}
