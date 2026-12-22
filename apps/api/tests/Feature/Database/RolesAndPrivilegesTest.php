<?php

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Audit\Models\AuditLogClientData;
use App\Modules\Identity\Models\User;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\Cleanup;
use Tests\Support\Sql;
use Tests\Support\Tenants;

// Database roles, FORCE RLS for the owner, BYPASSRLS of sf_maintenance,
// append-only audit and the SECURITY DEFINER lookup. These tests commit data and clean up through sf_owner.

beforeEach(function (): void {
    Cleanup::all();
    $this->a = Tenants::create('Empresa A');
    $this->b = Tenants::create('Empresa B');
});

afterEach(function (): void {
    DB::connection('pgsql_owner')->unprepared('DROP TABLE IF EXISTS tests_invitations; DROP FUNCTION IF EXISTS tests_find_invitation(char)');
    Cleanup::all();
});

test('ISO-39: sf_app is not a superuser, has no BYPASSRLS, owns nothing and cannot do DDL', function (): void {
    $role = DB::selectOne('select rolsuper, rolbypassrls, rolcreatedb, rolcreaterole, rolreplication from pg_roles where rolname = current_user');

    expect(DB::selectOne('select current_user as u')->u)->toBe('sf_app')
        ->and([$role->rolsuper, $role->rolbypassrls, $role->rolcreatedb, $role->rolcreaterole, $role->rolreplication])->each->toBeFalse()
        ->and(DB::selectOne("select count(*) c from pg_tables where schemaname = 'public' and tableowner = 'sf_app'")->c)->toBe(0)
        ->and(Sql::state(fn () => DB::statement('CREATE TABLE sf_app_must_not_create (id int)')))->toBe('42501')
        ->and(Sql::state(fn () => DB::statement('ALTER TABLE roles DISABLE ROW LEVEL SECURITY')))->toBe('42501')
        ->and(Sql::state(fn () => DB::statement('ALTER TABLE roles NO FORCE ROW LEVEL SECURITY')))->toBe('42501');
});

test('sf_owner owns the tables without BYPASSRLS; sf_maintenance has BYPASSRLS and is not a superuser', function (): void {
    $roles = collect(DB::connection('pgsql_owner')->select("select rolname, rolsuper, rolbypassrls, rolcanlogin from pg_roles where rolname in ('sf_owner', 'sf_app', 'sf_maintenance')"))->keyBy('rolname');

    expect($roles['sf_owner']->rolbypassrls)->toBeFalse()->and($roles['sf_owner']->rolsuper)->toBeFalse()
        ->and($roles['sf_app']->rolbypassrls)->toBeFalse()
        ->and($roles['sf_maintenance']->rolbypassrls)->toBeTrue()->and($roles['sf_maintenance']->rolsuper)->toBeFalse()
        ->and(DB::connection('pgsql_owner')->selectOne("select count(*) c from pg_tables where schemaname = 'public' and tableowner <> 'sf_owner'")->c)->toBe(0);
});

test('sf_app has only the minimum privileges on each table', function (): void {
    $expected = [
        'companies' => ['SELECT', 'INSERT', 'UPDATE'],
        'users' => ['SELECT', 'INSERT', 'UPDATE'],
        'company_user' => ['SELECT', 'INSERT', 'UPDATE'],
        'permissions' => ['SELECT'],
        'roles' => ['SELECT', 'INSERT', 'UPDATE', 'DELETE'],
        'role_permissions' => ['SELECT', 'INSERT', 'UPDATE', 'DELETE'],
        'company_counters' => ['SELECT', 'INSERT', 'UPDATE'],
        'audit_logs' => ['SELECT', 'INSERT'],
        'audit_log_client_data' => ['SELECT', 'INSERT'],
        'password_reset_tokens' => ['SELECT', 'INSERT', 'UPDATE', 'DELETE'],
        'failed_jobs' => ['SELECT', 'INSERT', 'DELETE'],
        'idempotency_keys' => ['SELECT', 'INSERT', 'UPDATE', 'DELETE'],
        'invitations' => ['SELECT', 'INSERT', 'UPDATE', 'DELETE'],
        'notifications' => ['SELECT', 'INSERT', 'UPDATE'],
        'notification_attempts' => ['SELECT', 'INSERT'],
        // soft delete only: the application never issues a DELETE on a customer or its parts (BR-CUS-13)
        'customers' => ['SELECT', 'INSERT', 'UPDATE'],
        'customer_contacts' => ['SELECT', 'INSERT', 'UPDATE'],
        'customer_addresses' => ['SELECT', 'INSERT', 'UPDATE'],
        'customer_assets' => ['SELECT', 'INSERT', 'UPDATE'],
        // the catalog and the technician profile are archived, never deleted; the specialties are a plain list replaced as a whole
        'service_categories' => ['SELECT', 'INSERT', 'UPDATE'],
        'services' => ['SELECT', 'INSERT', 'UPDATE'],
        'technicians' => ['SELECT', 'INSERT', 'UPDATE'],
        'technician_specialties' => ['SELECT', 'INSERT', 'UPDATE', 'DELETE'],
    ];

    foreach ($expected as $table => $allowed) {
        $granted = collect(['SELECT', 'INSERT', 'UPDATE', 'DELETE', 'TRUNCATE', 'REFERENCES', 'TRIGGER'])
            ->filter(fn (string $privilege): bool => DB::selectOne('select has_table_privilege(current_user, ?, ?) as p', [$table, $privilege])->p)
            ->values()->all();

        expect($granted)->toEqualCanonicalizing($allowed, "privileges on $table");
    }
});

test('FORCE RLS applies to the owner; only sf_maintenance (BYPASSRLS) sees every company', function (): void {
    // Without a tenant: sf_app and the owner see nothing, the maintenance role sees both companies.
    expect(DB::selectOne('select count(*) c from companies')->c)->toBe(0)
        ->and(DB::connection('pgsql_owner')->selectOne('select count(*) c from companies')->c)->toBe(0)
        ->and(DB::connection('maintenance')->selectOne('select count(*) c from companies')->c)->toBe(2);

    // With the context set, the owner is limited to that tenant like everybody else.
    Sql::tenant('pgsql_owner', $this->a->id());
    expect(DB::connection('pgsql_owner')->selectOne('select count(*) c from companies')->c)->toBe(1)
        ->and(DB::connection('pgsql_owner')->selectOne('select id from companies')->id)->toBe($this->a->id());
    Sql::tenant('pgsql_owner', null);
});

test('ISO-23, ISO-25 and ISO-26: as owner with the context set, composite keys and checks refuse cross tenant data', function (): void {
    $ownerDb = DB::connection('pgsql_owner');
    Sql::tenant('pgsql_owner', $this->a->id());

    $roleOfB = app(TenantContext::class)->run($this->b->id(), fn () => DB::selectOne("select id from roles where key = 'technician'")->id);

    // ISO-23: a role_permissions row of A pointing to a role of B (FK (company_id, role_id)).
    expect(Sql::state(fn () => $ownerDb->insert("insert into role_permissions (company_id, role_id, permission_code, scope) values (?, ?, 'billing.manage', 'all')", [$this->a->id(), $roleOfB]), 'pgsql_owner'))->toBe('23503');

    // ISO-25: a link whose role does not exist in the company, or a link pointing to a deactivator of another company.
    $user = $this->a->addMember('technician');
    $other = User::factory()->create();
    expect(Sql::state(fn () => $ownerDb->insert("insert into company_user (company_id, user_id, role_key) values (?, ?, 'ghost_role')", [$this->a->id(), $other->getKey()]), 'pgsql_owner'))->toBe('23503')
        ->and(Sql::state(fn () => $ownerDb->insert("insert into company_user (company_id, user_id, role_key, invited_by) values (?, ?, 'technician', ?)", [$this->a->id(), $other->getKey(), $this->b->owner->getKey()]), 'pgsql_owner'))->toBe('23503');

    // ISO-26: a second Owner in the same company (partial unique index), and a customer link without customer_id (CHECK).
    expect(Sql::state(fn () => $ownerDb->insert("insert into company_user (company_id, user_id, role_key) values (?, ?, 'owner')", [$this->a->id(), $other->getKey()]), 'pgsql_owner'))->toBe('23505')
        ->and(Sql::state(fn () => $ownerDb->insert("insert into company_user (company_id, user_id, role_key) values (?, ?, 'customer')", [$this->a->id(), $other->getKey()]), 'pgsql_owner'))->toBe('23514');

    Sql::tenant('pgsql_owner', null);
    expect($user)->not->toBeNull();
});

test('ISO-37: audit_logs refuses UPDATE and DELETE for sf_app (privilege), the owner (trigger) and maintenance UPDATE; maintenance may DELETE', function (): void {
    $log = $this->a->run(fn () => AuditLog::factory()->create());
    $clientRow = ['audit_log_id' => $log->getKey(), 'ip' => '203.0.113.7', 'user_agent' => 'phpunit'];
    $this->a->run(fn () => AuditLogClientData::query()->create($clientRow));

    // sf_app: no UPDATE or DELETE privilege.
    $this->a->run(function () use ($log): void {
        expect(Sql::state(fn () => DB::update("update audit_logs set reason = 'x' where id = ?", [$log->getKey()])))->toBe('42501')
            ->and(Sql::state(fn () => DB::delete('delete from audit_logs where id = ?', [$log->getKey()])))->toBe('42501')
            ->and(Sql::state(fn () => DB::update("update audit_log_client_data set user_agent = 'x'")))->toBe('42501');
    });

    // sf_owner has the privileges (it owns the table) but the trigger refuses.
    Sql::tenant('pgsql_owner', $this->a->id());
    $ownerDb = DB::connection('pgsql_owner');
    expect(Sql::state(fn () => $ownerDb->update("update audit_logs set reason = 'x' where id = ?", [$log->getKey()]), 'pgsql_owner'))->toBe('23001')
        ->and(Sql::state(fn () => $ownerDb->delete('delete from audit_logs where id = ?', [$log->getKey()]), 'pgsql_owner'))->toBe('23001')
        ->and(Sql::state(fn () => $ownerDb->update("update audit_log_client_data set user_agent = 'x'"), 'pgsql_owner'))->toBe('23001');
    Sql::tenant('pgsql_owner', null);

    // sf_maintenance: no UPDATE privilege either, DELETE (retention) allowed and cascades to the client data.
    $maintenance = DB::connection('maintenance');
    expect(Sql::state(fn () => $maintenance->update("update audit_logs set reason = 'x'"), 'maintenance'))->toBe('42501')
        ->and(Sql::state(fn () => $maintenance->delete('delete from audit_logs where id = ?', [$log->getKey()]), 'maintenance'))->toBeNull()
        ->and($maintenance->selectOne('select count(*) c from audit_logs')->c)->toBe(0)
        ->and($maintenance->selectOne('select count(*) c from audit_log_client_data')->c)->toBe(0);
});

test('the connection session runs in UTC', function (): void {
    expect(DB::selectOne("select current_setting('TimeZone') as tz")->tz)->toBe('UTC');
});

test('a SECURITY DEFINER function owned by sf_maintenance finds a row by token for sf_app without tenant context', function (): void {
    $owner = DB::connection('pgsql_owner');
    $token = str_repeat('a', 64);

    $owner->unprepared(<<<'SQL'
        CREATE TABLE tests_invitations (
            id uuid PRIMARY KEY DEFAULT uuidv7(),
            company_id uuid NOT NULL REFERENCES companies (id),
            token_hash char(64) NOT NULL UNIQUE
        );
        ALTER TABLE tests_invitations ENABLE ROW LEVEL SECURITY;
        ALTER TABLE tests_invitations FORCE ROW LEVEL SECURITY;
        CREATE POLICY tenant_isolation ON tests_invitations
            USING (company_id = nullif(current_setting('app.company_id', true), '')::uuid)
            WITH CHECK (company_id = nullif(current_setting('app.company_id', true), '')::uuid);
        GRANT SELECT ON tests_invitations TO sf_app;
        GRANT SELECT ON tests_invitations TO sf_maintenance;
        SQL);

    Sql::tenant('pgsql_owner', $this->a->id());
    $owner->insert('insert into tests_invitations (company_id, token_hash) values (?, ?)', [$this->a->id(), $token]);
    Sql::tenant('pgsql_owner', null);

    $createFunction = <<<'SQL'
        CREATE FUNCTION tests_find_invitation(p_token_hash char(64)) RETURNS TABLE (id uuid, company_id uuid)
        LANGUAGE sql STABLE SECURITY DEFINER SET search_path = pg_catalog, public
        AS $$ SELECT i.id, i.company_id FROM public.tests_invitations i WHERE i.token_hash = p_token_hash $$;
        REVOKE ALL ON FUNCTION tests_find_invitation(char) FROM PUBLIC;
        GRANT EXECUTE ON FUNCTION tests_find_invitation(char) TO sf_app;
        SQL;

    // Finding: owned by sf_owner, FORCE RLS still applies inside the function and it returns nothing.
    $owner->unprepared($createFunction);
    expect(DB::select('select * from tests_find_invitation(?)', [$token]))->toBe([]);

    // Recipe: hand the function to sf_maintenance (BYPASSRLS). The migration grants CREATE on the schema
    // only for the ALTER ... OWNER TO and revokes it right after.
    $owner->unprepared('GRANT CREATE ON SCHEMA public TO sf_maintenance; ALTER FUNCTION tests_find_invitation(char) OWNER TO sf_maintenance; REVOKE CREATE ON SCHEMA public FROM sf_maintenance');

    $found = DB::select('select * from tests_find_invitation(?)', [$token]);
    expect($found)->toHaveCount(1)
        ->and($found[0]->company_id)->toBe($this->a->id())
        // A wrong token finds nothing, and sf_app still cannot read the table directly.
        ->and(DB::select('select * from tests_find_invitation(?)', [str_repeat('b', 64)]))->toBe([])
        ->and(DB::selectOne('select count(*) c from tests_invitations')->c)->toBe(0)
        ->and(DB::selectOne("select has_schema_privilege('sf_maintenance', 'public', 'CREATE') as can_create")->can_create)->toBeFalse();
});
