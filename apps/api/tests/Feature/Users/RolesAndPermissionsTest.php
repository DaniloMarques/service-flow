<?php

use App\Modules\Identity\Rbac\PermissionMatrix;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Route;
use Tests\Support\Browser;
use Tests\Support\OpenApiContract;
use Tests\Support\ResetValkey;
use Tests\Support\SignedIn;
use Tests\Support\Tenants;

// US-TEN-12 (AC-TEN-12-01, 02) and the read only matrix of SCR-20 (UX-07): the catalog of permissions and the five roles of the
// company, exactly as the database enforces them. There is no way to create or change a role (US-TEN-09, AC-TEN-09-02).

uses(DatabaseTransactions::class);

beforeEach(function (): void {
    ResetValkey::sessionsAndLimits();
    $this->a = Tenants::create('Empresa A');
    $this->b = Tenants::create('Empresa B');
    $this->owner = SignedIn::as($this, $this->a, 'owner');
});

test('GET /permissions lists the whole catalog with the phase of each permission and whether it has effect now', function (): void {
    $response = $this->owner->get('/api/v1/permissions');

    $response->assertOk()->assertJsonPath('meta.total', 48)->assertJsonPath('meta.last_page', 1)->assertJsonPath('links.next', null);
    OpenApiContract::assertOperation($response, 'listPermissions');
    $byCode = collect($response->json('data'))->keyBy('code');
    expect($byCode->keys()->all())->toEqualCanonicalizing(PermissionMatrix::codes())
        ->and($byCode['work_orders.close'])->toMatchArray(['module' => 'work_orders', 'phase' => 'F4', 'description_key' => 'permissions.work_orders.close', 'effective' => true])
        ->and($byCode['quotes.manage']['effective'])->toBeFalse()->and($byCode['quotes.manage']['phase'])->toBe('F5')
        ->and($byCode['billing.manage']['effective'])->toBeFalse()->and($byCode['billing.manage']['phase'])->toBe('F6');
});

test('AC-TEN-12-01: GET /roles answers the five system roles with the grants that the database enforces, in the order of the matrix', function (): void {
    $response = $this->owner->get('/api/v1/roles');

    $response->assertOk()->assertJsonPath('meta.total', 5);
    OpenApiContract::assertOperation($response, 'listRoles');
    $roles = collect($response->json('data'));
    expect($roles->pluck('key')->all())->toBe(['owner', 'administrator', 'dispatcher', 'technician', 'customer'])
        ->and($roles->pluck('is_system')->unique()->all())->toBe([true])
        ->and($roles->pluck('name')->all())->toBe(['Owner', 'Administrator', 'Dispatcher', 'Technician', 'Customer']);

    foreach ($roles as $role) {
        $served = collect($role['permissions'])->pluck('scope', 'code')->all();
        expect($served)->toEqualCanonicalizing(PermissionMatrix::grantsFor($role['key']), "grants of {$role['key']}");
    }
});

test('AC-TEN-12-02: the Dispatcher of the MVP holds no finance.view and no quotes, the technician sees only the own scope, nothing F5 or F6 has effect', function (): void {
    $roles = collect($this->owner->get('/api/v1/roles')->json('data'))->keyBy('key');
    $dispatcher = collect($roles['dispatcher']['permissions'])->pluck('scope', 'code');
    $technician = collect($roles['technician']['permissions'])->pluck('scope', 'code');

    expect($dispatcher->has('finance.view'))->toBeFalse()->and($dispatcher->keys()->filter(fn ($code) => str_starts_with($code, 'quotes.'))->all())->toBe([])
        ->and($dispatcher['work_orders.close'])->toBe('all')
        ->and($technician['work_orders.view'])->toBe('own')->and($technician->has('users.manage'))->toBeFalse();

    $permissions = collect($this->owner->get('/api/v1/permissions')->json('data'))->where('effective', true)->pluck('code')->all();
    foreach ($roles as $role) {
        expect(array_diff(array_column($role['permissions'], 'code'), $permissions))->toBe([], "no ineffective permission is granted to {$role['key']}");
    }

    // and no route of the phase asks for a permission that is not in force (the guard of BR-PER-11)
    $effective = collect($this->owner->get('/api/v1/permissions')->json('data'))->keyBy('code');
    foreach (Route::getRoutes() as $route) {
        foreach ($route->gatherMiddleware() as $middleware) {
            if (is_string($middleware) && str_starts_with($middleware, 'permission:')) {
                foreach (explode(',', substr($middleware, 11)) as $code) {
                    expect($effective[$code]['effective'] ?? false)->toBeTrue("{$route->uri()} requires $code");
                }
            }
        }
    }
});

test('AC-TEN-09-02: there is no route to create, edit or delete a role or a permission (405), and no per company data crosses', function (): void {
    foreach (['/api/v1/roles', '/api/v1/permissions', '/api/v1/roles/administrator'] as $uri) {
        foreach (['POST', 'PUT', 'PATCH', 'DELETE'] as $method) {
            $response = $this->owner->call($method, $uri, ['key' => 'ghost', 'name' => 'Ghost']);
            expect($response->getStatusCode())->toBeIn([404, 405], "$method $uri");
        }
    }
    $this->owner->call('POST', '/api/v1/roles', ['key' => 'ghost'])->assertStatus(405)->assertJsonPath('code', 'method_not_allowed');
    expect(collect($this->owner->get('/api/v1/roles')->json('data'))->pluck('key')->all())->not->toContain('ghost');
});

test('only users.view reads the matrix: 403 for dispatcher and technician, 401 without a session', function (): void {
    foreach (['/api/v1/permissions' => 'listPermissions', '/api/v1/roles' => 'listRoles'] as $uri => $operation) {
        foreach (['dispatcher', 'technician'] as $role) {
            $response = SignedIn::as($this, $this->a, $role)->get($uri);
            $response->assertForbidden();
            OpenApiContract::assertOperation($response, $operation, 403);
        }
        SignedIn::as($this, $this->a, 'administrator')->get($uri)->assertOk();
        (new Browser($this))->get($uri)->assertUnauthorized();
    }
});

test('each company has its own roles: what A reads is the matrix of A (ids of the roles never appear)', function (): void {
    $response = $this->owner->get('/api/v1/roles');

    expect(json_encode($response->json()))->not->toContain($this->b->id())->not->toContain('role_id')->not->toContain('company_id');
});
