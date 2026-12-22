<?php

namespace App\Support\Logging;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Log;
use PDOException;
use Throwable;

/**
 * How a failed query is logged (NFR-OBS-01): the class, the SQLSTATE and the SQL with its `?` placeholders. The message of
 * the exception is never logged: it carries the bound values (Laravel) and the DETAIL and CONTEXT lines of PostgreSQL, which hold the
 * failing row, so a name, an e-mail or a phone number would reach the log through any constraint violation.
 *
 * The whole family is covered, because the class changes with the nesting: `QueryException` and its children
 * (`UniqueConstraintViolationException`), and the `DeadlockException` that Laravel makes of a deadlock inside a nested transaction,
 * which is a `PDOException` and not a `QueryException` and keeps the `QueryException` as `previous`. Any exception that has one of
 * them in its chain is reported this way and not by the default report, which would print the message of the whole chain.
 */
final class DatabaseErrorReport
{
    /** The database exception in the chain of the exception (the one itself first), or null when it has none. */
    public static function causeOf(Throwable $e): ?Throwable
    {
        $found = null;
        for ($current = $e; $current !== null; $current = $current->getPrevious()) {
            if ($current instanceof QueryException) {
                return $current;
            }
            if ($current instanceof PDOException) {
                $found ??= $current;
            }
        }

        return $found;
    }

    /** Logs the exception when a database error is in its chain; true when it did, so that the default report is skipped. */
    public static function report(Throwable $e): bool
    {
        $cause = self::causeOf($e);
        if ($cause === null) {
            return false;
        }

        $info = $cause instanceof PDOException ? $cause->errorInfo : null;
        $code = $cause->getCode();
        Log::error('Database query failed', [
            'exception_class' => $e::class,
            'sqlstate' => (string) ($info[0] ?? (is_string($code) && $code !== '' ? $code : 'unknown')),
            'sql' => $cause instanceof QueryException ? $cause->getSql() : null,
        ]);

        return true;
    }
}
