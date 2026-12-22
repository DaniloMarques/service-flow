<?php

use App\Modules\Identity\Contracts\TechnicianLifecycle;
use App\Modules\Identity\Models\CompanyUser;
use App\Modules\Identity\Models\User;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Workforce\Contracts\TechnicianOrderGuard;
use App\Modules\Workforce\Models\Technician;
use App\Modules\Workforce\Support\NoTechnicianOrders;
use App\Modules\Workforce\Support\TechnicianProfiles;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Tests\Support\Browser;
use Tests\Support\OpenApiContract;
use Tests\Support\ResetValkey;
use Tests\Support\SignedIn;
use Tests\Support\Tenants;

// The permission of each technician route by role (BR-PER-03, BR-PER-04, BR-PER-09), the Policy behind it, the 401 without a session,
// and the two ports (the orders and the lifecycle that user administration uses).

uses(DatabaseTransactions::class);

beforeEach(function (): void {
    ResetValkey::sessionsAndLimits();
    $this->a = Tenants::create('Empresa A');
    foreach (['administrator', 'dispatcher', 'technician'] as $role) {
        $this->a->addMember($role);
    }
});

/** The 7 operations that the module implements, with the permission each one asks for. */
function technicianRoutes(): array
{
    $t = (string) Str::uuid7();

    return [
        'listTechnicians' => ['technicians.view', 'get', '/technicians', []],
        'createTechnician' => ['technicians.manage', 'post', '/technicians', ['user_id' => $t]],
        'getTechnician' => ['technicians.view', 'get', "/technicians/$t", []],
        'updateTechnician' => ['technicians.manage', 'patch', "/technicians/$t", ['phone' => '11977776666']],
        'archiveTechnician' => ['technicians.manage', 'post', "/technicians/$t/archive", []],
        'deactivateTechnician' => ['technicians.manage', 'post', "/technicians/$t/deactivate", []],
        'reactivateTechnician' => ['technicians.manage', 'post', "/technicians/$t/reactivate", []],
    ];
}

test('BR-PER-03: every technician route asks for the permission of the contract, and each role gets 403 exactly where the matrix says', function (): void {
    $granted = [
        'owner' => ['technicians.view', 'technicians.manage'],
        'administrator' => ['technicians.view', 'technicians.manage'],
        'dispatcher' => ['technicians.view'],
        'technician' => ['technicians.view'],
    ];
    $routes = technicianRoutes();
    $contract = collect(OpenApiContract::operations());

    foreach ($routes as $operation => [$permission]) {
        expect($contract[$operation]['permission'])->toBe($permission, "$operation asks for the permission of the contract");
    }

    foreach ($granted as $role => $permissions) {
        $browser = SignedIn::as($this, $this->a, $role);
        foreach ($routes as $operation => [$permission, $method, $path, $body]) {
            $response = $browser->{$method}('/api/v1'.$path, $body);

            if (in_array($permission, $permissions, true)) {
                expect($response->getStatusCode())->not->toBe(403, "$role on $operation");
            } else {
                expect($response->getStatusCode())->toBe(403, "$role on $operation");
                OpenApiContract::assertOperation($response, $operation, 403);
            }
        }
    }
});

test('a request without a session is a 401 on every technician route', function (): void {
    $anonymous = new Browser($this);

    foreach (technicianRoutes() as $operation => [, $method, $path, $body]) {
        $anonymous->{$method}('/api/v1'.$path, $body)->assertUnauthorized();
    }
});

test('the Policy is the second line: view follows the scope of technicians.view (all, or the own profile), manage is technicians.manage', function (): void {
    $tec1 = $this->a->members['technician'];
    [$own, $other] = $this->a->run(function () use ($tec1): array {
        $second = User::factory()->create();
        CompanyUser::query()->create(['user_id' => $second->getKey(), 'role_key' => 'technician']);

        return [Technician::query()->create(['user_id' => $tec1->getKey()]), Technician::query()->create(['user_id' => $second->getKey()])];
    });
    $matrix = [
        'owner' => ['own' => ['view' => true, 'manage' => true], 'other' => ['view' => true, 'manage' => true]],
        'administrator' => ['own' => ['view' => true, 'manage' => true], 'other' => ['view' => true, 'manage' => true]],
        'dispatcher' => ['own' => ['view' => true, 'manage' => false], 'other' => ['view' => true, 'manage' => false]],
        'technician' => ['own' => ['view' => true, 'manage' => false], 'other' => ['view' => false, 'manage' => false]],
    ];

    foreach ($matrix as $role => $cases) {
        $user = $role === 'owner' ? $this->a->owner : $this->a->addMember($role);
        // the profile that is "own" is the one of the user acting, so the Technician acts as tec1
        $subject = $role === 'technician' ? $tec1 : $user;
        app(TenantContext::class)->run($this->a->id(), function () use ($subject, $role, $cases, $own, $other): void {
            foreach (['own' => $own, 'other' => $other] as $which => $technician) {
                foreach ($cases[$which] as $ability => $allowed) {
                    expect(Gate::forUser($subject)->allows($ability, $technician))->toBe($allowed, "$role may $ability the $which profile");
                }
            }
        }, (string) $subject->getKey(), $role);
    }
});

test('the ports: the orders are the null implementation for now, and user administration talks to the profiles through the lifecycle of Workforce', function (): void {
    expect(app(TechnicianOrderGuard::class))->toBeInstanceOf(NoTechnicianOrders::class)
        ->and(app(TechnicianOrderGuard::class)->blocking((string) Str::uuid7()))->toBe(['orders' => [], 'total' => 0])
        ->and(app(TechnicianOrderGuard::class)->activeCounts([(string) Str::uuid7()]))->toBe([])
        ->and(app(TechnicianLifecycle::class))->toBeInstanceOf(TechnicianProfiles::class);
});

test('GET /technicians/{id}/work-orders is not implemented yet: it is the only technician operation that stays in the list of the orders package', function (): void {
    $notImplemented = require base_path('tests/Support/openapi-not-implemented.php');
    $technicians = array_values(array_filter($notImplemented, fn (string $operation): bool => str_contains(strtolower($operation), 'technician')));

    expect($technicians)->toBe(['listTechnicianWorkOrders']);
    SignedIn::as($this, $this->a, 'owner')->get('/api/v1/technicians/'.Str::uuid7().'/work-orders')->assertNotFound();
});
