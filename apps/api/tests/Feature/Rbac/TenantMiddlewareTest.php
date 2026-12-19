<?php

use App\Modules\Identity\Http\SessionActiveCompanyResolver;
use App\Modules\Identity\Models\CompanyUser;
use App\Modules\Identity\Models\Role;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Tests\Support\Sql;
use Tests\Support\Tenants;

// Integration point of authentication with the tenant (auth-authz.md 6 and 10): an authenticated user
// (actingAs; not the real login) plus the active company of the session.

uses(DatabaseTransactions::class);

beforeEach(function (): void {
    $this->a = Tenants::create('Empresa A');
    $this->b = Tenants::create('Empresa B');

    Route::middleware(['web', 'auth', 'tenant'])->get('/__probe/tenant', fn () => response()->json([
        'context' => app(TenantContext::class)->idOrNull(),
        'session' => Sql::session()['company'],
        'role' => app(TenantContext::class)->roleKey(),
        'roles_visible' => Role::query()->count(),
        'own_links' => DB::table('company_user')->count(),
    ]));
    Route::middleware(['web', 'auth', 'tenant'])->post('/__probe/echo', fn () => response()->json(['context' => app(TenantContext::class)->idOrNull()]));
    Route::middleware(['web', 'auth', 'tenant'])->get('/__probe/explode', fn () => throw new RuntimeException('boom'));
    Route::middleware(['web', 'auth', 'tenant', 'permission:work_orders.close'])->get('/__probe/close', fn () => response()->json(['ok' => true]));
    Route::middleware(['web', 'auth', 'tenant', 'permission:users.manage,company.settings'])->get('/__probe/admin', fn () => response()->json(['ok' => true]));
    Route::middleware(['web', 'auth', 'tenant', 'permission:nope.nope'])->get('/__probe/typo', fn () => response()->json(['ok' => true]));
});

function active(string $companyId): array
{
    return [SessionActiveCompanyResolver::SESSION_KEY => $companyId];
}

test('without authentication the probe answers 401 and no tenant is set', function (): void {
    $this->getJson('/__probe/tenant')->assertUnauthorized();

    expect(app(TenantContext::class)->idOrNull())->toBeNull();
});

test('an authenticated user without an active company in the session gets 401 problem+json', function (): void {
    $this->actingAs($this->a->owner)->getJson('/__probe/tenant')
        ->assertUnauthorized()
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonPath('code', 'unauthenticated');
});

test('the tenant context comes from the active link, reaches the database session and is cleared afterwards', function (): void {
    $dispatcher = $this->a->addMember('dispatcher');

    $this->actingAs($dispatcher)->withSession(active($this->a->id()))->getJson('/__probe/tenant')
        ->assertOk()
        ->assertExactJson([
            'context' => $this->a->id(),
            'session' => $this->a->id(),
            'role' => 'dispatcher',
            'roles_visible' => 5,
            'own_links' => 2,
        ]);

    expect(app(TenantContext::class)->idOrNull())->toBeNull()
        ->and(Sql::session())->toBe(['company' => '', 'user' => '']);
});

test('ISO-19: company_id in the header, query or body never chooses the tenant', function (): void {
    $user = $this->a->owner;
    $forged = $this->b->id();

    $this->actingAs($user)->withSession(active($this->a->id()))
        ->getJson("/__probe/tenant?company_id=$forged", ['X-Company-Id' => $forged])
        ->assertOk()->assertJsonPath('context', $this->a->id());

    $this->actingAs($user)->withSession(active($this->a->id()))
        ->postJson('/__probe/echo', ['company_id' => $forged], ['X-Company-Id' => $forged])
        ->assertOk()->assertJsonPath('context', $this->a->id());
});

test('an active company without an active link answers 401 (cannot pick a company by session)', function (): void {
    // The owner of A has no link in B.
    $this->actingAs($this->a->owner)->withSession(active($this->b->id()))->getJson('/__probe/tenant')
        ->assertUnauthorized()->assertJsonPath('code', 'session_revoked');

    expect(Sql::session()['company'])->toBe('');
});

test('a deactivated link answers 401 on the next request (BR-USR-06), the same account stays valid elsewhere', function (): void {
    $account = $this->a->addMember('dispatcher');
    $this->b->run(fn () => CompanyUser::query()->create(['user_id' => $account->getKey(), 'role_key' => 'technician']));

    $this->actingAs($account)->withSession(active($this->a->id()))->getJson('/__probe/tenant')->assertOk();

    $this->a->run(fn () => CompanyUser::query()->where('user_id', $account->getKey())->update(['status' => 'inactive', 'deactivated_at' => now()]));

    $this->actingAs($account)->withSession(active($this->a->id()))->getJson('/__probe/tenant')->assertUnauthorized();
    $this->actingAs($account)->withSession(active($this->b->id()))->getJson('/__probe/tenant')
        ->assertOk()->assertJsonPath('context', $this->b->id())->assertJsonPath('role', 'technician');
});

test('two requests in a row see only their own tenant', function (): void {
    $this->actingAs($this->a->owner)->withSession(active($this->a->id()))->getJson('/__probe/tenant')->assertOk()->assertJsonPath('context', $this->a->id());
    $this->actingAs($this->b->owner)->withSession(active($this->b->id()))->getJson('/__probe/tenant')->assertOk()->assertJsonPath('context', $this->b->id())->assertJsonPath('roles_visible', 5);

    expect(Sql::session()['company'])->toBe('');
});

test('ISO-43 (HTTP): a request that ends in an exception leaves no tenant behind', function (): void {
    $this->actingAs($this->a->owner)->withSession(active($this->a->id()))->getJson('/__probe/explode')->assertStatus(500);

    expect(app(TenantContext::class)->idOrNull())->toBeNull()
        ->and(Sql::session())->toBe(['company' => '', 'user' => '']);
});

test('the permission middleware answers 403 problem+json to roles without the permission and 200 to the others', function (): void {
    foreach (['technician', 'customer', 'administrator'] as $role) {
        $member = $this->a->addMember($role);
        $response = $this->actingAs($member)->withSession(active($this->a->id()))->getJson('/__probe/close');

        if ($role === 'administrator') {
            $response->assertOk();
        } else {
            $response->assertForbidden()->assertHeader('Content-Type', 'application/problem+json')->assertJsonPath('code', 'forbidden');
        }
    }

    // The Dispatcher closes orders; the Owner too. Multiple permissions: all of them are required.
    $this->actingAs($this->a->addMember('dispatcher'))->withSession(active($this->a->id()))->getJson('/__probe/close')->assertOk();
    $this->actingAs($this->a->addMember('dispatcher'))->withSession(active($this->a->id()))->getJson('/__probe/admin')->assertForbidden();
    $this->actingAs($this->a->owner)->withSession(active($this->a->id()))->getJson('/__probe/admin')->assertOk();
});

test('the same account is checked against the role of the active company only', function (): void {
    $account = $this->a->addMember('technician');
    $this->b->run(fn () => CompanyUser::query()->create(['user_id' => $account->getKey(), 'role_key' => 'administrator']));

    $this->actingAs($account)->withSession(active($this->a->id()))->getJson('/__probe/admin')->assertForbidden();
    $this->actingAs($account)->withSession(active($this->b->id()))->getJson('/__probe/admin')->assertOk();
});

test('a permission code that is not in the matrix fails loudly instead of allowing', function (): void {
    $this->withoutExceptionHandling();

    expect(fn () => $this->actingAs($this->a->owner)->withSession(active($this->a->id()))->getJson('/__probe/typo'))
        ->toThrow(LogicException::class);
});
