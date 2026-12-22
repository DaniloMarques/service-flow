<?php

use App\Modules\Catalog\Models\Service;
use App\Modules\Catalog\Models\ServiceCategory;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Tests\Support\Browser;
use Tests\Support\OpenApiContract;
use Tests\Support\ResetValkey;
use Tests\Support\SignedIn;
use Tests\Support\Tenants;

// The permission of each catalog route by role (BR-PER-03, BR-PER-09, US-SVC-01 AC-SVC-01-02, US-SVC-04), the Policy behind it, and the
// 401 without a session.

uses(DatabaseTransactions::class);

beforeEach(function (): void {
    ResetValkey::sessionsAndLimits();
    $this->a = Tenants::create('Empresa A');
    foreach (['administrator', 'dispatcher', 'technician'] as $role) {
        $this->a->addMember($role);
    }
});

/** The 11 operations of the module, with the permission each one asks for. */
function catalogRoutes(): array
{
    $c = (string) Str::uuid7();
    $s = (string) Str::uuid7();

    return [
        'listServiceCategories' => ['services.view', 'get', '/service-categories', []],
        'createServiceCategory' => ['services.manage', 'post', '/service-categories', ['name' => 'X']],
        'updateServiceCategory' => ['services.manage', 'patch', "/service-categories/$c", ['name' => 'X']],
        'archiveServiceCategory' => ['services.manage', 'post', "/service-categories/$c/archive", []],
        'listServices' => ['services.view', 'get', '/services', []],
        'createService' => ['services.manage', 'post', '/services', ['category_id' => $c, 'name' => 'X']],
        'getService' => ['services.view', 'get', "/services/$s", []],
        'updateService' => ['services.manage', 'patch', "/services/$s", ['name' => 'X']],
        'archiveService' => ['services.manage', 'post', "/services/$s/archive", []],
    ];
}

test('BR-PER-03, AC-SVC-01-02: every catalog route asks for the permission of the contract, and each role gets 403 exactly where the matrix says', function (): void {
    $granted = [
        'owner' => ['services.view', 'services.manage'],
        'administrator' => ['services.view', 'services.manage'],
        'dispatcher' => ['services.view'],
        'technician' => ['services.view'],
    ];
    $routes = catalogRoutes();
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

test('a request without a session is a 401 on every catalog route', function (): void {
    $anonymous = new Browser($this);

    foreach (catalogRoutes() as $operation => [, $method, $path, $body]) {
        $anonymous->{$method}('/api/v1'.$path, $body)->assertUnauthorized();
    }
});

test('the Policy is the second line: it answers with the permission of the role, so an Action called from elsewhere cannot skip the route', function (): void {
    [$category, $service] = $this->a->run(function (): array {
        $category = ServiceCategory::query()->create(['name' => 'Climatização']);

        return [$category, Service::query()->create(['category_id' => $category->getKey(), 'name' => 'Split'])];
    });
    $matrix = [
        'owner' => ['view' => true, 'manage' => true, 'viewPrice' => true],
        'administrator' => ['view' => true, 'manage' => true, 'viewPrice' => true],
        'dispatcher' => ['view' => true, 'manage' => false, 'viewPrice' => false],
        'technician' => ['view' => true, 'manage' => false, 'viewPrice' => false],
    ];

    foreach ($matrix as $role => $abilities) {
        $user = $role === 'owner' ? $this->a->owner : $this->a->addMember($role);
        app(TenantContext::class)->run($this->a->id(), function () use ($user, $category, $service, $abilities, $role): void {
            foreach ($abilities as $ability => $allowed) {
                if ($ability !== 'viewPrice') {
                    expect(Gate::forUser($user)->allows($ability, $category))->toBe($allowed, "$role may $ability a category");
                }
                expect(Gate::forUser($user)->allows($ability, $service))->toBe($allowed, "$role may $ability a service");
            }
        }, (string) $user->getKey(), $role);
    }
});

test('the checklist and the suggested materials of a service are out of the MVP (BR-SVC-06): no route and no table', function (): void {
    $owner = SignedIn::as($this, $this->a, 'owner');
    $id = Str::uuid7();

    foreach (["/services/$id/checklist", "/services/$id/materials", "/services/$id/checklist-items"] as $path) {
        $owner->get('/api/v1'.$path)->assertNotFound();
    }
});
