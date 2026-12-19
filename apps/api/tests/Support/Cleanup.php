<?php

namespace Tests\Support;

use Illuminate\Support\Facades\DB;

/**
 * Tests that must commit data (real connections, parallel processes, owner and maintenance roles)
 * cannot rely on a per-test transaction. They clean up through sf_owner: TRUNCATE is not subject to RLS.
 * The permission catalog and the migrations table are kept.
 */
final class Cleanup
{
    public static function all(): void
    {
        $owner = DB::connection('pgsql_owner');

        $owner->unprepared('DROP TABLE IF EXISTS tests_attachments, tests_idempotency_keys, tests_work_orders');
        $owner->unprepared(
            'TRUNCATE audit_log_client_data, audit_logs, company_counters, role_permissions, company_user, roles, companies, user_remember_tokens, users, failed_jobs',
        );
    }
}
