<?php

use Illuminate\Support\Facades\DB;

// ARQ-01, ARQ-02, ARQ-03 and ISO-38 (multi-tenancy.md 12.4 and 12.11): the schema itself is the subject.
// Catalog queries run as sf_app: pg_catalog is readable by every role.

/** Closed list of tables without company_id (data-model.md 4.2); companies is the root and migrations is Laravel's. */
const GLOBAL_TABLES = ['users', 'permissions', 'password_reset_tokens', 'user_remember_tokens', 'failed_jobs', 'companies', 'migrations'];

/** @return list<string> */
function publicTables(): array
{
    return array_column(DB::select("select relname from pg_class where relkind = 'r' and relnamespace = 'public'::regnamespace and relname !~ '^tests_' order by 1"), 'relname');
}

/** @return list<string> tables that have a company_id column */
function tablesWithCompanyId(): array
{
    return array_column(DB::select("select c.relname from pg_class c join pg_attribute a on a.attrelid = c.oid and a.attname = 'company_id' and not a.attisdropped where c.relkind = 'r' and c.relnamespace = 'public'::regnamespace and c.relname !~ '^tests_' order by 1"), 'relname');
}

/** @return list<string> */
function pgArray(string $literal): array
{
    return $literal === '{}' ? [] : explode(',', trim($literal, '{}'));
}

test('ARQ-01: every table has company_id NOT NULL with a foreign key to companies, except the closed list of global tables', function (): void {
    $withoutCompanyId = array_values(array_diff(publicTables(), tablesWithCompanyId()));

    expect($withoutCompanyId)->toEqualCanonicalizing(GLOBAL_TABLES);

    foreach (tablesWithCompanyId() as $table) {
        $column = DB::selectOne("select a.attnotnull from pg_attribute a where a.attrelid = ?::regclass and a.attname = 'company_id'", [$table]);
        $fk = DB::selectOne("select count(*) c from pg_constraint c where c.contype = 'f' and c.conrelid = ?::regclass and c.confrelid = 'companies'::regclass and (select array_agg(attname::text) from pg_attribute where attrelid = c.conrelid and attnum = any (c.conkey)) = array['company_id']", [$table]);

        expect($column->attnotnull)->toBeTrue("$table.company_id NOT NULL")
            ->and($fk->c)->toBeGreaterThanOrEqual(1, "$table.company_id references companies");
    }
});

test('ARQ-02: every foreign key between tenant tables is composite with company_id, every business unique includes it', function (): void {
    $tenant = tablesWithCompanyId();

    $foreignKeys = DB::select(<<<'SQL'
        select c.conname, child.relname as child, parent.relname as parent,
          (select array_agg(a.attname::text order by u.ord) from unnest(c.conkey) with ordinality u(k, ord) join pg_attribute a on a.attrelid = c.conrelid and a.attnum = u.k) as cols,
          (select array_agg(a.attname::text order by u.ord) from unnest(c.confkey) with ordinality u(k, ord) join pg_attribute a on a.attrelid = c.confrelid and a.attnum = u.k) as refcols
        from pg_constraint c
        join pg_class child on child.oid = c.conrelid
        join pg_class parent on parent.oid = c.confrelid
        where c.contype = 'f' and child.relnamespace = 'public'::regnamespace and child.relname !~ '^tests_'
        SQL);

    $checked = 0;
    foreach ($foreignKeys as $fk) {
        if (! in_array($fk->child, $tenant, true) || ! in_array($fk->parent, $tenant, true)) {
            continue; // towards companies (root) or a global table
        }

        $checked++;
        expect(pgArray($fk->cols))->toContain('company_id')
            ->and(pgArray($fk->refcols))->toContain('company_id');
    }
    // company_user x3 (roles, invited_by, deactivated_by), role_permissions, audit_log_client_data, idempotency_keys (company_user),
    // invitations x2 (roles, created_by), notifications (recipient), notification_attempts (notifications), customers (created_by),
    // the three parts of a customer (customer), the installation address of the equipment, company_user.customer_id,
    // services (category), technicians (company_user), technician_specialties (technician),
    // work_orders x9 (customer, address, contact, asset, service, technician, created_by, closed_by, cancelled_by), work_order_assignments x4
    // (order, technician, assigned_by, unassigned_by), work_order_status_history x2 (order, actor), work_order_comments x2 (order, author), work_order_attachments x3 (order, uploaded_by, deleted_by), work_order_materials x2 (order, created_by)
    expect($checked)->toBe(41);

    $uniques = DB::select(<<<'SQL'
        select t.relname as tbl, i.relname as idx,
          (select array_agg(a.attname::text) from pg_attribute a where a.attrelid = t.oid and a.attnum = any (x.indkey::int2[])) as cols
        from pg_index x join pg_class t on t.oid = x.indrelid join pg_class i on i.oid = x.indexrelid
        where x.indisunique and not x.indisprimary and t.relnamespace = 'public'::regnamespace and t.relname !~ '^tests_'
        SQL);

    // The one global unique of a tenant table: the public acceptance of an invitation finds the row by the hash of its token,
    // before any tenant is known (data-model.md 7.8).
    // The key of an attachment object (data-model.md 7.22): it begins with the id of the company, so it is unique across the bucket and no two companies can ever share one.
    $globalUniques = ['invitations_token_hash_unique', 'work_order_attachments_storage_key_unique'];

    foreach ($uniques as $unique) {
        if (in_array($unique->tbl, $tenant, true) && ! in_array($unique->idx, $globalUniques, true)) {
            expect(pgArray($unique->cols))->toContain('company_id');
        }
    }
});

test('ARQ-03 and ISO-38: RLS is enabled, forced and has a policy on every tenant table and on companies', function (): void {
    $tables = [...tablesWithCompanyId(), 'companies'];

    foreach ($tables as $table) {
        $state = DB::selectOne('select relrowsecurity, relforcerowsecurity from pg_class where oid = ?::regclass', [$table]);
        $policies = DB::select('select pg_get_expr(polqual, polrelid) as using_expr, pg_get_expr(polwithcheck, polrelid) as check_expr from pg_policy where polrelid = ?::regclass', [$table]);

        expect($state->relrowsecurity)->toBeTrue("$table RLS enabled")
            ->and($state->relforcerowsecurity)->toBeTrue("$table RLS forced")
            ->and($policies)->not->toBeEmpty("$table has a policy")
            ->and($policies[0]->using_expr)->toContain('app.company_id')
            ->and($policies[0]->check_expr)->toContain('app.company_id');
    }
});

test('global tables stay without RLS and the list matches data-model.md 4.2', function (): void {
    foreach (['users', 'permissions', 'password_reset_tokens', 'failed_jobs'] as $table) {
        expect(DB::selectOne('select relrowsecurity from pg_class where oid = ?::regclass', [$table])->relrowsecurity)->toBeFalse($table);
    }
});

test('only the tables of the finished packages exist: the rest of phases 4 to 7 is not created yet (data-model.md 4.1)', function (): void {
    // MVP tables created so far. A new table moves from $future to here.
    $createdInPhase4 = ['idempotency_keys', 'invitations', 'notifications', 'notification_attempts', 'customers', 'customer_contacts', 'customer_addresses', 'customer_assets', 'service_categories', 'services', 'technicians', 'technician_specialties', 'work_orders', 'work_order_assignments', 'work_order_status_history', 'work_order_comments', 'work_order_attachments', 'work_order_materials'];

    $future = [
        'company_settings', 'teams', 'team_members', 'working_hours', 'availability_blocks', 'quotes',
        'quote_items', 'quote_approvals', 'payments', 'notification_preferences', 'customer_attachments', 'report_exports',
        'plans', 'subscriptions', 'subscription_events', 'webhook_endpoints', 'webhook_deliveries',
        // Not created by design: Redis holds cache, queue and sessions; remember-me tokens live in user_remember_tokens.
        'sessions', 'cache', 'cache_locks', 'jobs', 'job_batches', 'personal_access_tokens',
    ];

    expect(array_values(array_intersect($future, publicTables())))->toBe([]);

    $expected = array_merge($createdInPhase4, ['audit_log_client_data', 'audit_logs', 'companies', 'company_counters', 'company_user', 'failed_jobs', 'migrations', 'password_reset_tokens', 'permissions', 'role_permissions', 'roles', 'user_remember_tokens', 'users']);
    sort($expected);
    expect(publicTables())->toBe($expected);
});

test('uuid primary keys are native uuid columns', function (): void {
    foreach (['companies', 'users', 'roles', 'audit_logs'] as $table) {
        $type = DB::selectOne("select format_type(a.atttypid, a.atttypmod) t from pg_attribute a where a.attrelid = ?::regclass and a.attname = 'id'", [$table]);

        expect($type->t)->toBe('uuid');
    }
});
