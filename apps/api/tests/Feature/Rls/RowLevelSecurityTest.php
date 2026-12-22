<?php

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Audit\Models\AuditLogClientData;
use App\Modules\Identity\Models\CompanyUser;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Tenancy\Exceptions\NoTenantContext;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Sql;
use Tests\Support\Tenants;

// ISO-33 to ISO-36 and ISO-40 (multi-tenancy.md 12.4), always as sf_app and inside a per-test transaction.

uses(DatabaseTransactions::class);

beforeEach(function (): void {
    $this->a = Tenants::create('Empresa A');
    $this->b = Tenants::create('Empresa B');
    $this->a->addMember('technician');
    $this->b->addMember('technician');

    foreach ([$this->a, $this->b] as $tenant) {
        $tenant->run(function () use ($tenant): void {
            $log = AuditLog::factory()->create();
            AuditLogClientData::query()->create(['audit_log_id' => $log->getKey(), 'ip' => '203.0.113.1', 'user_agent' => 'phpunit']);
            $tenant->company->setAttribute('log_id', $log->getKey());
            DB::insert("insert into idempotency_keys (company_id, user_id, route, key, request_hash, expires_at) values (?, ?, 'things.store', 'seed-key', ?, now() + interval '1 hour')", [$tenant->id(), $tenant->owner->getKey(), str_repeat('a', 64)]);
            DB::insert("insert into invitations (company_id, email, role_key, token_hash, expires_at, created_by) values (?, 'seed@example.test', 'technician', ?, now() + interval '7 days', ?)", [$tenant->id(), hash('sha256', 'seed-'.$tenant->id()), $tenant->owner->getKey()]);
            $notificationId = (string) Str::uuid7();
            DB::insert("insert into notifications (id, company_id, type, recipient_email, locale, dedup_key) values (?, ?, 'user_invitation', 'seed@example.test', 'pt-BR', ?)", [$notificationId, $tenant->id(), hash('sha256', 'seed-'.$tenant->id())]);
            DB::insert("insert into notification_attempts (company_id, notification_id, outcome) values (?, ?, 'sent')", [$tenant->id(), $notificationId]);
            $customerId = (string) Str::uuid7();
            DB::insert("insert into customers (id, company_id, type, name, email, created_by) values (?, ?, 'company', 'Cliente semente', 'semente@example.test', ?)", [$customerId, $tenant->id(), $tenant->owner->getKey()]);
            DB::insert("insert into customer_contacts (company_id, customer_id, name, email) values (?, ?, 'Contato', 'contato@example.test')", [$tenant->id(), $customerId]);
            $addressId = (string) Str::uuid7();
            DB::insert("insert into customer_addresses (id, company_id, customer_id, label, street, city, state, postal_code) values (?, ?, ?, 'Sede', 'Rua A', 'Sao Paulo', 'SP', '01001000')", [$addressId, $tenant->id(), $customerId]);
            DB::insert("insert into customer_assets (company_id, customer_id, asset_type) values (?, ?, 'Split')", [$tenant->id(), $customerId]);
            $categoryId = (string) Str::uuid7();
            DB::insert("insert into service_categories (id, company_id, name) values (?, ?, 'Climatização')", [$categoryId, $tenant->id()]);
            $serviceId = (string) Str::uuid7();
            DB::insert("insert into services (id, company_id, category_id, name) values (?, ?, ?, 'Limpeza semente')", [$serviceId, $tenant->id(), $categoryId]);
            $technicianId = (string) Str::uuid7();
            DB::insert('insert into technicians (id, company_id, user_id) values (?, ?, ?)', [$technicianId, $tenant->id(), $tenant->members['technician']->getKey()]);
            DB::insert("insert into technician_specialties (company_id, technician_id, name) values (?, ?, 'Split')", [$tenant->id(), $technicianId]);
            // an order of the technician, with its assignment and its history (the tables)
            $orderId = (string) Str::uuid7();
            DB::insert("insert into work_orders (id, company_id, number_seq, number_year, customer_id, address_id, service_id, technician_id, status, description, estimated_duration_minutes, created_by) values (?, ?, 1, 2026, ?, ?, ?, ?, 'assigned', 'Ordem semente do teste de RLS.', 60, ?)", [$orderId, $tenant->id(), $customerId, $addressId, $serviceId, $technicianId, $tenant->owner->getKey()]);
            DB::insert('insert into work_order_assignments (company_id, work_order_id, technician_id, assigned_at, assigned_by) values (?, ?, ?, now(), ?)', [$tenant->id(), $orderId, $technicianId, $tenant->owner->getKey()]);
            DB::insert("insert into work_order_status_history (company_id, work_order_id, transition_code, from_status, to_status, actor_user_id, occurred_at) values (?, ?, 'T01', 'open', 'assigned', ?, now())", [$tenant->id(), $orderId, $tenant->owner->getKey()]);
            // a comment, an attachment and a material of the order (the tables)
            DB::insert("insert into work_order_comments (company_id, work_order_id, author_user_id, body) values (?, ?, ?, 'Comentário semente.')", [$tenant->id(), $orderId, $tenant->owner->getKey()]);
            $attachmentId = (string) Str::uuid7();
            DB::insert("insert into work_order_attachments (id, company_id, work_order_id, uploaded_by, original_filename, content_type, declared_size_bytes, storage_key) values (?, ?, ?, ?, 'foto.jpg', 'image/jpeg', 100, ?)", [$attachmentId, $tenant->id(), $orderId, $tenant->owner->getKey(), 'companies/'.$tenant->id().'/work-orders/'.$orderId.'/attachments/'.$attachmentId]);
            DB::insert("insert into work_order_materials (company_id, work_order_id, description, quantity, created_by) values (?, ?, 'Parafuso', 1, ?)", [$tenant->id(), $orderId, $tenant->owner->getKey()]);
            // a second technician user without a profile, for the valid row of `technicians`
            $spare = User::factory()->create();
            DB::insert("insert into company_user (company_id, user_id, role_key) values (?, ?, 'technician')", [$tenant->id(), $spare->getKey()]);
        });
    }
});

/** Tables with company_id plus companies (the root, filtered by id). */
function tenantTables(): array
{
    $tables = collect(DB::select("select c.relname from pg_class c join pg_attribute a on a.attrelid = c.oid and a.attname = 'company_id' and not a.attisdropped where c.relkind = 'r' and c.relnamespace = 'public'::regnamespace and c.relname not like 'tests\\_%' order by 1"))->pluck('relname')->all();

    return [...$tables, 'companies'];
}

/** One valid row per tenant table, for the given company (so that only RLS can refuse it). */
function validRow(string $table, string $companyId, string $roleId, string $logId, string $userId): array
{
    return match ($table) {
        'companies' => ['id' => (string) Str::uuid7(), 'name' => 'Intrusa'],
        'roles' => ['company_id' => $companyId, 'key' => 'extra_role', 'name' => 'Extra'],
        'company_user' => ['company_id' => $companyId, 'user_id' => User::factory()->create()->getKey(), 'role_key' => 'technician'],
        'role_permissions' => ['company_id' => $companyId, 'role_id' => $roleId, 'permission_code' => 'billing.manage', 'scope' => 'all'],
        'company_counters' => ['company_id' => $companyId, 'name' => 'quote', 'last_value' => 0],
        'audit_logs' => ['company_id' => $companyId, 'entity_type' => 'company', 'entity_id' => (string) Str::uuid7(), 'event_type' => 'company.x', 'actor_type' => 'system', 'occurred_at' => now()],
        'audit_log_client_data' => ['company_id' => $companyId, 'audit_log_id' => $logId],
        'idempotency_keys' => ['company_id' => $companyId, 'user_id' => $userId, 'route' => 'things.store', 'key' => 'k-'.Str::random(8), 'request_hash' => str_repeat('b', 64), 'expires_at' => now()->addHour()],
        'invitations' => ['company_id' => $companyId, 'email' => Str::lower(Str::random(8)).'@example.test', 'role_key' => 'technician', 'token_hash' => hash('sha256', Str::random(40)), 'expires_at' => now()->addDays(7), 'created_by' => $userId],
        'notifications' => ['company_id' => $companyId, 'type' => 'user_invitation', 'recipient_email' => 'x@example.test', 'locale' => 'pt-BR', 'dedup_key' => hash('sha256', Str::random(40))],
        'notification_attempts' => ['company_id' => $companyId, 'notification_id' => app(TenantContext::class)->run($companyId, fn () => DB::table('notifications')->value('id')), 'outcome' => 'sent'],
        'customers' => ['company_id' => $companyId, 'type' => 'individual', 'name' => 'Intrusa', 'email' => 'intrusa@example.test', 'created_by' => $userId],
        'customer_contacts' => ['company_id' => $companyId, 'customer_id' => app(TenantContext::class)->run($companyId, fn () => DB::table('customers')->value('id')), 'name' => 'Intrusa', 'email' => 'intrusa@example.test'],
        'customer_addresses' => ['company_id' => $companyId, 'customer_id' => app(TenantContext::class)->run($companyId, fn () => DB::table('customers')->value('id')), 'label' => 'X', 'street' => 'Rua', 'city' => 'Cidade', 'state' => 'SP', 'postal_code' => '01001000'],
        'customer_assets' => ['company_id' => $companyId, 'customer_id' => app(TenantContext::class)->run($companyId, fn () => DB::table('customers')->value('id')), 'asset_type' => 'Split'],
        'service_categories' => ['company_id' => $companyId, 'name' => 'Intrusa'],
        'services' => ['company_id' => $companyId, 'category_id' => app(TenantContext::class)->run($companyId, fn () => DB::table('service_categories')->value('id')), 'name' => 'Intrusa'],
        'technicians' => ['company_id' => $companyId, 'user_id' => app(TenantContext::class)->run($companyId, fn () => DB::table('company_user')->where('role_key', 'technician')->whereNotIn('user_id', DB::table('technicians')->select('user_id'))->value('user_id'))],
        'technician_specialties' => ['company_id' => $companyId, 'technician_id' => app(TenantContext::class)->run($companyId, fn () => DB::table('technicians')->value('id')), 'name' => 'Intrusa'],
        'work_orders' => ['company_id' => $companyId, 'number_seq' => 99, 'number_year' => 2026, 'customer_id' => app(TenantContext::class)->run($companyId, fn () => DB::table('customers')->value('id')), 'address_id' => app(TenantContext::class)->run($companyId, fn () => DB::table('customer_addresses')->value('id')), 'service_id' => app(TenantContext::class)->run($companyId, fn () => DB::table('services')->value('id')), 'description' => 'Ordem intrusa de teste.', 'estimated_duration_minutes' => 60, 'created_by' => $userId],
        'work_order_assignments' => ['company_id' => $companyId, 'work_order_id' => app(TenantContext::class)->run($companyId, fn () => DB::table('work_orders')->value('id')), 'technician_id' => app(TenantContext::class)->run($companyId, fn () => DB::table('technicians')->value('id')), 'assigned_at' => now(), 'assigned_by' => $userId, 'unassigned_at' => now()->addMinute(), 'unassigned_by' => $userId],
        'work_order_comments' => ['company_id' => $companyId, 'work_order_id' => app(TenantContext::class)->run($companyId, fn () => DB::table('work_orders')->value('id')), 'author_user_id' => $userId, 'body' => 'Comentário intruso.'],
        'work_order_attachments' => ['company_id' => $companyId, 'work_order_id' => app(TenantContext::class)->run($companyId, fn () => DB::table('work_orders')->value('id')), 'uploaded_by' => $userId, 'original_filename' => 'intruso.jpg', 'content_type' => 'image/jpeg', 'declared_size_bytes' => 100, 'storage_key' => 'companies/'.$companyId.'/work-orders/x/attachments/'.Str::uuid7()],
        'work_order_materials' => ['company_id' => $companyId, 'work_order_id' => app(TenantContext::class)->run($companyId, fn () => DB::table('work_orders')->value('id')), 'description' => 'Intruso', 'quantity' => 1, 'created_by' => $userId],
        'work_order_status_history' => ['company_id' => $companyId, 'work_order_id' => app(TenantContext::class)->run($companyId, fn () => DB::table('work_orders')->value('id')), 'transition_code' => 'T04', 'from_status' => 'assigned', 'to_status' => 'open', 'actor_user_id' => $userId, 'occurred_at' => now()],
    };
}

test('the table list covers every tenant table that exists', function (): void {
    expect(tenantTables())->toEqualCanonicalizing(['roles', 'company_user', 'role_permissions', 'company_counters', 'audit_logs', 'audit_log_client_data', 'idempotency_keys', 'invitations', 'notifications', 'notification_attempts', 'customers', 'customer_contacts', 'customer_addresses', 'customer_assets', 'service_categories', 'services', 'technicians', 'technician_specialties', 'work_orders', 'work_order_assignments', 'work_order_status_history', 'work_order_comments', 'work_order_attachments', 'work_order_materials', 'companies']);
});

test('ISO-33: without a tenant context every tenant table returns zero rows and refuses INSERT', function (): void {
    $app = app(TenantContext::class);
    $roleId = $this->a->run(fn () => Role::query()->where('key', 'technician')->value('id'));
    $logId = $this->a->run(fn () => AuditLog::query()->value('id'));

    // The rows exist: with the context set each table shows data.
    foreach (tenantTables() as $table) {
        $count = $app->run($this->a->id(), fn () => DB::table($table)->count());
        expect($count)->toBeGreaterThan(0, "$table has rows for A");
    }

    // No context: zero rows, never all rows.
    expect($app->idOrNull())->toBeNull()->and(Sql::session()['company'])->toBe('');
    foreach (tenantTables() as $table) {
        expect(DB::table($table)->count())->toBe(0, "$table without context");
    }

    // No context: INSERT is refused by the policy (row level security violation).
    foreach (tenantTables() as $table) {
        $row = validRow($table, $this->a->id(), $roleId, $logId, $this->a->owner->getKey());
        expect(Sql::state(fn () => DB::table($table)->insert($row)))->toBe('42501', "INSERT into $table without context");
    }

    // The same rows are accepted with the right context, which proves the refusal above was the policy.
    $freshLogId = $this->a->run(fn () => AuditLog::factory()->create()->getKey());
    foreach (tenantTables() as $table) {
        $row = validRow($table, $this->a->id(), $roleId, $freshLogId, $this->a->owner->getKey());
        // A new company is only accepted under its own id (the signup sets the context first).
        $app->run($table === 'companies' ? $row['id'] : $this->a->id(), fn () => expect(Sql::state(fn () => DB::table($table)->insert($row)))->toBeNull("INSERT into $table with context"));
    }
});

test('ISO-34: with context A, counts, UPDATE and DELETE without WHERE only touch A', function (): void {
    $app = app(TenantContext::class);

    $app->run($this->a->id(), function (): void {
        expect(DB::table('roles')->count())->toBe(5)
            ->and(DB::table('company_user')->count())->toBe(3)
            ->and(DB::update("update roles set name = 'Changed'"))->toBe(5)
            ->and(DB::delete('delete from role_permissions'))->toBeGreaterThan(0)
            ->and(DB::table('role_permissions')->count())->toBe(0);
    });

    // B is intact.
    $app->run($this->b->id(), function (): void {
        expect(DB::table('roles')->where('name', 'Changed')->count())->toBe(0)
            ->and(DB::table('roles')->count())->toBe(5)
            ->and(DB::table('role_permissions')->count())->toBeGreaterThan(0);
    });
});

test('ISO-35: with context A, writing a row of B (INSERT or moving a row by UPDATE) violates the policy', function (): void {
    $app = app(TenantContext::class);
    $roleId = $this->a->run(fn () => Role::query()->where('key', 'technician')->value('id'));
    $logId = $this->a->run(fn () => AuditLog::query()->value('id'));

    $app->run($this->a->id(), function () use ($roleId, $logId): void {
        foreach (['roles', 'company_user', 'role_permissions', 'company_counters', 'audit_logs', 'audit_log_client_data', 'idempotency_keys', 'invitations', 'notifications', 'notification_attempts', 'customers', 'customer_contacts', 'customer_addresses', 'customer_assets', 'service_categories', 'services', 'technicians', 'technician_specialties', 'work_orders', 'work_order_assignments', 'work_order_status_history', 'work_order_comments', 'work_order_attachments', 'work_order_materials'] as $table) {
            $row = validRow($table, $this->b->id(), $roleId, $logId, $this->b->owner->getKey());
            expect(Sql::state(fn () => DB::table($table)->insert($row)))->toBe('42501', "INSERT of a B row into $table");
        }

        expect(Sql::state(fn () => DB::table('companies')->insert(['id' => $this->b->id(), 'name' => 'Duplicata'])))->toBe('42501')
            ->and(Sql::state(fn () => DB::update('update roles set company_id = ?', [$this->b->id()])))->toBe('42501')
            ->and(Sql::state(fn () => DB::update('update companies set id = ?', [(string) Str::uuid7()])))->toBe('42501');
    });
});

test('ISO-36: with global scopes off, a row of B is still invisible (RLS), and without context the scope fails closed', function (): void {
    $app = app(TenantContext::class);
    $roleOfB = $this->b->run(fn () => Role::query()->where('key', 'owner')->value('id'));

    $app->run($this->a->id(), function () use ($roleOfB): void {
        expect(Role::query()->count())->toBe(5)
            ->and(Role::withoutGlobalScopes()->count())->toBe(5)
            ->and(Role::withoutGlobalScopes()->find($roleOfB))->toBeNull()
            ->and(Role::withoutGlobalScopes()->where('company_id', $this->b->id())->count())->toBe(0)
            ->and(CompanyUser::withoutGlobalScopes()->count())->toBe(3);
    });

    // No context: the Eloquent scope throws, and with the scope off the database returns nothing.
    expect(fn () => Role::query()->count())->toThrow(NoTenantContext::class)
        ->and(Role::withoutGlobalScopes()->count())->toBe(0);
});

test('the scope refuses to create a row for another company than the context', function (): void {
    app(TenantContext::class)->run($this->a->id(), function (): void {
        $role = new Role(['key' => 'forged_role', 'name' => 'Forged']);
        $role->company_id = $this->b->id();

        expect(fn () => $role->save())->toThrow(LogicException::class);

        $created = Role::query()->create(['key' => 'real_role', 'name' => 'Real', 'company_id' => $this->b->id()]);
        expect($created->company_id)->toBe($this->a->id());
    });
});

test('ISO-40: company_user with only app.user_id shows just the links of that account, never other accounts', function (): void {
    $app = app(TenantContext::class);
    $technician = $this->a->members['technician'];

    // The same account also joins company B (N:N).
    $this->b->run(fn () => CompanyUser::query()->create(['user_id' => $technician->getKey(), 'role_key' => 'dispatcher']));

    $app->setUser($technician->getKey());

    $links = CompanyUser::ofAccount($technician->getKey())->get();
    expect($links)->toHaveCount(2)
        ->and($links->pluck('company_id')->all())->toEqualCanonicalizing([$this->a->id(), $this->b->id()])
        ->and(DB::table('company_user')->count())->toBe(2)
        ->and(DB::table('company_user')->where('user_id', $this->a->owner->getKey())->count())->toBe(0)
        // Only the account is known: no company data at all and no INSERT.
        ->and(DB::table('roles')->count())->toBe(0)
        ->and(DB::table('companies')->count())->toBe(0)
        ->and(Sql::state(fn () => DB::table('company_user')->insert(['company_id' => $this->a->id(), 'user_id' => User::factory()->create()->getKey(), 'role_key' => 'technician'])))->toBe('42501');

    $app->clear();
    expect(DB::table('company_user')->count())->toBe(0);
});

test('with company and user context, company_user shows the company links plus the own links elsewhere', function (): void {
    $technician = $this->a->members['technician'];
    $this->b->run(fn () => CompanyUser::query()->create(['user_id' => $technician->getKey(), 'role_key' => 'dispatcher']));

    app(TenantContext::class)->run($this->a->id(), function (): void {
        $seen = DB::table('company_user')->pluck('company_id', 'user_id');
        // Own link in B comes from the "user_id = app.user_id" branch; the owner of B is not visible.
        expect(DB::table('company_user')->count())->toBe(4)
            ->and($seen->has($this->b->owner->getKey()))->toBeFalse();
    }, $technician->getKey(), 'technician');
});

test('Eloquent models of other tenants are 404-like: find returns null for an id of B', function (): void {
    $roleOfB = $this->b->run(fn () => Role::query()->where('key', 'owner')->value('id'));

    app(TenantContext::class)->run($this->a->id(), fn () => expect(Role::query()->find($roleOfB))->toBeNull());
});
