<?php

use App\Modules\Identity\Models\CompanyUser;
use App\Modules\Identity\Models\Permission;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\RolePermission;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Rbac\PermissionChecker;
use App\Modules\Identity\Rbac\PermissionMatrix;
use App\Modules\Tenancy\Models\CompanyCounter;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Tests\Support\Sql;
use Tests\Support\Tenant;
use Tests\Support\Tenants;

// RBAC (business-rules.md 3.2, BR-PER-01/03/11): catalog, per-company seed, Gate and deny by default.

uses(DatabaseTransactions::class);

beforeEach(function (): void {
    $this->a = Tenants::create('Empresa A');
    $this->b = Tenants::create('Empresa B');
});

/** Gate answer for a member acting in the company (the middleware sets this context from the link). */
function can(Tenant $tenant, string $role, string $ability): bool
{
    $user = $tenant->addMember($role);

    return app(TenantContext::class)->run(
        $tenant->id(),
        fn (): bool => Gate::forUser($user)->allows($ability),
        $user->getKey(),
        $role,
    );
}

test('the global catalog has every permission of the matrix, with module and phase', function (): void {
    $rows = Permission::query()->get()->keyBy('code');

    expect($rows)->toHaveCount(48)
        ->and($rows->keys()->all())->toEqualCanonicalizing(PermissionMatrix::codes())
        ->and($rows['finance.view']->phase)->toBe('F4')
        ->and($rows['quotes.approve']->phase)->toBe('F5')
        ->and($rows['billing.manage']->phase)->toBe('F6')
        ->and($rows->pluck('phase')->unique()->sort()->values()->all())->toBe(['F4', 'F5', 'F6']);
});

test('sf_app cannot write the catalog', function (): void {
    expect(Sql::state(fn () => DB::table('permissions')->insert(['code' => 'x.y', 'module' => 'x', 'phase' => 'F4', 'description_key' => 'k'])))->toBe('42501')
        ->and(Sql::state(fn () => DB::table('permissions')->delete()))->toBe('42501');
});

test('each company gets the five system roles, the counter and the grants of its phase', function (): void {
    foreach ([$this->a, $this->b] as $tenant) {
        $tenant->run(function (): void {
            $roles = Role::query()->orderBy('key')->get();

            expect($roles->pluck('key')->all())->toBe(['administrator', 'customer', 'dispatcher', 'owner', 'technician'])
                ->and($roles->every(fn (Role $role): bool => $role->is_system))->toBeTrue()
                ->and(CompanyCounter::query()->where('name', 'work_order')->value('last_value'))->toBe(0);

            // Parity matrix x database (BR-PER-03), every role.
            foreach (PermissionMatrix::roles() as $key) {
                $stored = RolePermission::query()
                    ->whereIn('role_id', Role::query()->where('key', $key)->select('id'))
                    ->pluck('scope', 'permission_code')->all();

                expect($stored)->toEqual(PermissionMatrix::grantsFor($key, 'F4'), "grants of $key");
            }
        });
    }
});

test('the matrix of the business rules holds for every role (cells written by hand)', function (string $role, array $granted, array $denied): void {
    foreach ($granted as $permission) {
        expect(can($this->a, $role, $permission))->toBeTrue("$role should have $permission");
    }
    foreach ($denied as $permission) {
        expect(can($this->a, $role, $permission))->toBeFalse("$role should not have $permission");
    }
})->with([
    'owner' => ['owner', ['company.settings', 'users.manage', 'users.view', 'customers.delete', 'customers.view_sensitive', 'services.manage', 'technicians.manage', 'work_orders.close', 'work_orders.reopen', 'finance.view', 'dashboard.view'], ['billing.manage', 'company.transfer_ownership', 'quotes.approve', 'portal.view']],
    'administrator' => ['administrator', ['company.settings', 'users.manage', 'customers.delete', 'customers.view_sensitive', 'work_orders.cancel', 'finance.view'], ['billing.manage', 'company.transfer_ownership', 'webhooks.manage', 'portal.view']],
    'dispatcher' => ['dispatcher', ['customers.view', 'customers.create', 'customers.update', 'customers.assets', 'work_orders.create', 'work_orders.assign', 'work_orders.close', 'work_orders.cancel', 'work_orders.reopen', 'schedule.manage', 'services.view', 'technicians.view', 'dashboard.view'], ['finance.view', 'quotes.view', 'quotes.manage', 'users.view', 'users.manage', 'company.settings', 'customers.delete', 'customers.view_sensitive', 'services.manage', 'technicians.manage', 'billing.manage']],
    'technician' => ['technician', ['work_orders.view', 'work_orders.update_status', 'work_orders.comment', 'work_orders.attach', 'work_orders.materials', 'services.view', 'technicians.view', 'schedule.view', 'dashboard.view'], ['customers.view', 'customers.create', 'work_orders.create', 'work_orders.assign', 'work_orders.close', 'work_orders.cancel', 'work_orders.reopen', 'work_orders.update', 'work_orders.comment_public', 'finance.view', 'users.view', 'users.manage', 'company.settings', 'services.manage', 'schedule.manage', 'billing.manage']],
    'customer' => ['customer', [], ['work_orders.view', 'work_orders.create', 'customers.view', 'services.view', 'users.view', 'company.settings', 'dashboard.view', 'finance.view', 'portal.view', 'quotes.approve']],
]);

test('every permission of the catalog for every role matches the seeded grants (full matrix through the Gate)', function (): void {
    $mismatches = [];

    foreach (PermissionMatrix::roles() as $role) {
        $expected = PermissionMatrix::grantsFor($role, 'F4');
        foreach (PermissionMatrix::codes() as $code) {
            if (can($this->a, $role, $code) !== array_key_exists($code, $expected)) {
                $mismatches[] = "$role:$code";
            }
        }
    }

    expect($mismatches)->toBe([]);
});

test('scopes are kept: the technician has "own", the portal permission is "portal"', function (): void {
    $user = $this->a->addMember('technician');

    app(TenantContext::class)->run($this->a->id(), function () use ($user): void {
        $checker = app(PermissionChecker::class);

        expect($checker->scope($user, 'work_orders.view'))->toBe('own')
            ->and($checker->scope($user, 'services.view'))->toBe('all')
            ->and($checker->scope($user, 'work_orders.close'))->toBeNull();
    }, $user->getKey(), 'technician');

    expect(PermissionMatrix::grantsFor('customer', 'F5')['quotes.approve'])->toBe('portal');
});

test('BR-PER-11: F5 grants exist in the catalog but are seeded only from the phase', function (): void {
    expect(PermissionMatrix::grantsFor('dispatcher', 'F4'))->not->toHaveKeys(['finance.view', 'quotes.view', 'quotes.manage'])
        ->and(PermissionMatrix::grantsFor('dispatcher', 'F5'))->toHaveKeys(['finance.view', 'quotes.view', 'quotes.manage', 'reports.view'])
        ->and(PermissionMatrix::grantsFor('owner', 'F4'))->not->toHaveKey('audit.view')
        ->and(PermissionMatrix::grantsFor('owner', 'F5'))->toHaveKey('audit.view')
        ->and(PermissionMatrix::grantsFor('owner', 'F5'))->not->toHaveKey('billing.manage')
        ->and(PermissionMatrix::grantsFor('owner', 'F6'))->toHaveKey('billing.manage');

    config(['serviceflow.rbac_phase' => 'F5']);
    $future = Tenants::create('Empresa F5');
    expect(can($future, 'dispatcher', 'finance.view'))->toBeTrue()
        ->and(can($this->a, 'dispatcher', 'finance.view'))->toBeFalse();
});

test('deny by default: unknown abilities, no tenant context and a user other than the context user are refused', function (): void {
    $owner = $this->a->owner;
    $outsider = User::factory()->create();

    // Unknown ability.
    expect(app(TenantContext::class)->run($this->a->id(), fn () => Gate::forUser($owner)->allows('made.up'), $owner->getKey(), 'owner'))->toBeFalse();

    // No tenant context at all.
    expect(Gate::forUser($owner)->allows('company.settings'))->toBeFalse();

    // Context of A but a different user (or a user without link, role forged in memory): refused.
    app(TenantContext::class)->run($this->a->id(), function () use ($outsider): void {
        expect(Gate::forUser($outsider)->allows('company.settings'))->toBeFalse();
    }, $this->a->owner->getKey(), 'owner');

    // Role key that does not exist in the company: no grants.
    app(TenantContext::class)->run($this->a->id(), function () use ($owner): void {
        expect(Gate::forUser($owner)->allows('company.settings'))->toBeFalse();
    }, $owner->getKey(), 'nonexistent_role');

    // A guest is never allowed.
    expect(Gate::forUser(null)->allows('services.view'))->toBeFalse();
});

test('the role belongs to the link, so one account can be Owner here and Technician there', function (): void {
    $account = $this->a->addMember('technician');
    $this->b->run(fn () => CompanyUser::query()->create(['user_id' => $account->getKey(), 'role_key' => 'administrator']));

    $inA = app(TenantContext::class)->run($this->a->id(), fn () => Gate::forUser($account)->allows('users.manage'), $account->getKey(), 'technician');
    $inB = app(TenantContext::class)->run($this->b->id(), fn () => Gate::forUser($account)->allows('users.manage'), $account->getKey(), 'administrator');

    expect($inA)->toBeFalse()->and($inB)->toBeTrue();

    // The checker does not carry a decision from one company to the other.
    $both = [];
    foreach ([[$this->a, 'technician'], [$this->b, 'administrator'], [$this->a, 'technician']] as [$tenant, $role]) {
        $both[] = app(TenantContext::class)->run($tenant->id(), fn () => Gate::forUser($account)->allows('company.settings'), $account->getKey(), $role);
    }
    expect($both)->toBe([false, true, false]);
});

test('roles and grants of company B are invisible and unaffected by company A', function (): void {
    $before = $this->b->run(fn () => RolePermission::query()->count());

    $this->a->run(function (): void {
        RolePermission::query()->delete();
        Role::query()->where('key', 'dispatcher')->update(['name' => 'Renamed']);
    });

    expect($this->b->run(fn () => RolePermission::query()->count()))->toBe($before)
        ->and($this->b->run(fn () => Role::query()->where('key', 'dispatcher')->value('name')))->toBe('Dispatcher')
        ->and(can($this->b, 'dispatcher', 'work_orders.close'))->toBeTrue();
});
