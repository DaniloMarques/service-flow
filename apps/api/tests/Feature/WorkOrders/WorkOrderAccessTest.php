<?php

use App\Modules\Tenancy\TenantContext;
use App\Modules\WorkOrders\Models\WorkOrder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Tests\Support\Browser;
use Tests\Support\OpenApiContract;
use Tests\Support\Orders;
use Tests\Support\ResetValkey;
use Tests\Support\SignedIn;
use Tests\Support\Tenants;

// US-SEC-08 (AC-SEC-08-01) and BR-PER-03, BR-PER-04, BR-PER-05, BR-PER-09 for the eight routes of the orders: the permission each route asks for
// is the one of the contract, each role gets the 403 exactly where the matrix says (the permission is checked before the id is looked up), the
// session is required, and the Policy is the second line.

uses(DatabaseTransactions::class);

beforeEach(function (): void {
    ResetValkey::sessionsAndLimits();
    config(['serviceflow.rate_limits.api_authenticated_per_user_per_minute' => 1000000]);
    $this->a = Tenants::create('Empresa A');
    foreach (['administrator', 'dispatcher', 'technician'] as $role) {
        $this->a->addMember($role);
    }
    $this->fx = Orders::fixtures($this->a);
    $this->tech = Orders::technician($this->a);
    $this->order = Orders::inStatus($this->a, $this->fx, 'assigned', $this->tech);
});

/** The 8 operations with the permission each asks for, the method, the path and a valid body. */
function orderRoutes(object $test): array
{
    $o = $test->order;

    return [
        'listWorkOrders' => ['work_orders.view', 'get', '/work-orders', []],
        'createWorkOrder' => ['work_orders.create', 'post', '/work-orders', Orders::body($test->fx)],
        'getWorkOrderBoard' => ['work_orders.view', 'get', '/work-orders/board', []],
        'getWorkOrderBoardColumn' => ['work_orders.view', 'get', '/work-orders/board/open', []],
        'getWorkOrder' => ['work_orders.view', 'get', "/work-orders/$o", []],
        'updateWorkOrder' => ['work_orders.update', 'patch', "/work-orders/$o", ['priority' => 'low']],
        'listCustomerWorkOrders' => ['customers.view', 'get', "/customers/{$test->fx['customer']}/work-orders", []],
        'listTechnicianWorkOrders' => ['technicians.view', 'get', "/technicians/{$test->tech}/work-orders", []],
    ];
}

test('BR-PER-03: every route of the orders asks for the permission of the contract, and each role gets 403 exactly where the matrix says', function (): void {
    $granted = [
        'owner' => ['work_orders.view', 'work_orders.create', 'work_orders.update', 'customers.view', 'technicians.view'],
        'administrator' => ['work_orders.view', 'work_orders.create', 'work_orders.update', 'customers.view', 'technicians.view'],
        'dispatcher' => ['work_orders.view', 'work_orders.create', 'work_orders.update', 'customers.view', 'technicians.view'],
        // the Technician: the orders he sees, and the technician profile (his own); no creation, no edition, no customers (BR-PER-06)
        'technician' => ['work_orders.view', 'technicians.view'],
    ];
    $contract = collect(OpenApiContract::operations());
    foreach (orderRoutes($this) as $operation => [$permission]) {
        expect($contract[$operation]['permission'])->toBe($permission, "$operation asks for the permission of the contract");
    }

    foreach ($granted as $role => $permissions) {
        $browser = SignedIn::as($this, $this->a, $role);
        foreach (orderRoutes($this) as $operation => [$permission, $method, $path, $body]) {
            $response = $browser->{$method}('/api/v1'.$path, $body, $method === 'post' ? ['Idempotency-Key' => (string) Str::uuid()] : []);

            // The board asks for `work_orders.view` and the whole company (scope `all`): the Technician has the permission and is refused all the same
            $refused = ! in_array($permission, $permissions, true) || ($role === 'technician' && str_contains($operation, 'Board'));
            if (! $refused) {
                expect($response->getStatusCode())->not->toBe(403, "$role on $operation");
            } else {
                expect($response->getStatusCode())->toBe(403, "$role on $operation");
                OpenApiContract::assertOperation($response, $operation, 403);
            }
        }
    }
});

test('the Technician is a 403 on the board, the creation, the edition and the history of a customer, and reads the orders, the detail of his own and his own history', function (): void {
    $technician = SignedIn::as($this, $this->a, 'technician');

    foreach (['/api/v1/work-orders/board', '/api/v1/work-orders/board/open', "/api/v1/customers/{$this->fx['customer']}/work-orders"] as $path) {
        $technician->get($path)->assertForbidden();
    }
    $technician->post('/api/v1/work-orders', Orders::body($this->fx), ['Idempotency-Key' => 'k'])->assertForbidden();
    $technician->patch("/api/v1/work-orders/{$this->order}", ['priority' => 'low'])->assertForbidden();
    $technician->get('/api/v1/work-orders')->assertOk();
    $technician->get("/api/v1/work-orders/{$this->order}")->assertOk();
    $technician->get("/api/v1/technicians/{$this->tech}/work-orders")->assertOk();
});

test('a request without a session is a 401 on every route of the orders', function (): void {
    $anonymous = new Browser($this);

    foreach (orderRoutes($this) as $operation => [, $method, $path, $body]) {
        $response = $anonymous->{$method}('/api/v1'.$path, $body);
        $response->assertUnauthorized();
        OpenApiContract::assertOperation($response, $operation, 401);
    }
});

test('the Policy is the second line: view follows the scope of work_orders.view (all, or the orders of the own profile), update is work_orders.update, the board needs all', function (): void {
    $technicianUser = $this->a->members['technician'];
    $other = Orders::inStatus($this->a, $this->fx, 'open');
    // the order of the technician of the fixture, and one that is nobody's: the Technician may view the first only
    $mine = $this->a->run(fn () => WorkOrder::query()->findOrFail($this->order));
    $nobodys = $this->a->run(fn () => WorkOrder::query()->findOrFail($other));
    $matrix = [
        'owner' => ['view' => [true, true], 'update' => [true, true], 'board' => true],
        'administrator' => ['view' => [true, true], 'update' => [true, true], 'board' => true],
        'dispatcher' => ['view' => [true, true], 'update' => [true, true], 'board' => true],
        'technician' => ['view' => [true, false], 'update' => [false, false], 'board' => false],
    ];

    foreach ($matrix as $role => $abilities) {
        $user = $role === 'owner' ? $this->a->owner : ($role === 'technician' ? $technicianUser : $this->a->addMember($role));
        app(TenantContext::class)->run($this->a->id(), function () use ($user, $mine, $nobodys, $abilities, $role): void {
            foreach (['view', 'update'] as $ability) {
                expect(Gate::forUser($user)->allows($ability, $mine))->toBe($abilities[$ability][0], "$role may $ability his order")
                    ->and(Gate::forUser($user)->allows($ability, $nobodys))->toBe($abilities[$ability][1], "$role may $ability an order that is not his");
            }
            expect(Gate::forUser($user)->allows('view-work-order-board'))->toBe($abilities['board'], "$role may see the board");
        }, (string) $user->getKey(), $role);
    }
});

test('the contract of every answer: 200, 201, 404 and 422 of the routes are checked against openapi.yaml', function (): void {
    $dispatcher = SignedIn::as($this, $this->a, 'dispatcher');

    OpenApiContract::assertOperation($dispatcher->get('/api/v1/work-orders'), 'listWorkOrders');
    OpenApiContract::assertOperation($dispatcher->get('/api/v1/work-orders/board'), 'getWorkOrderBoard');
    OpenApiContract::assertOperation($dispatcher->get('/api/v1/work-orders/board/assigned'), 'getWorkOrderBoardColumn');
    OpenApiContract::assertOperation($dispatcher->get("/api/v1/work-orders/{$this->order}"), 'getWorkOrder');
    OpenApiContract::assertOperation($dispatcher->get('/api/v1/work-orders/'.Str::uuid()), 'getWorkOrder', 404);
    OpenApiContract::assertOperation($dispatcher->patch('/api/v1/work-orders/'.Str::uuid(), ['priority' => 'low']), 'updateWorkOrder', 404);
    OpenApiContract::assertOperation($dispatcher->patch("/api/v1/work-orders/{$this->order}", ['description' => 'curta']), 'updateWorkOrder', 422);
    OpenApiContract::assertOperation($dispatcher->post('/api/v1/work-orders', ['description' => 'curta'], ['Idempotency-Key' => 'k1']), 'createWorkOrder', 422);
    OpenApiContract::assertOperation($dispatcher->get("/api/v1/customers/{$this->fx['customer']}/work-orders"), 'listCustomerWorkOrders');
    OpenApiContract::assertOperation($dispatcher->get("/api/v1/technicians/{$this->tech}/work-orders"), 'listTechnicianWorkOrders');
    OpenApiContract::assertOperation($dispatcher->get('/api/v1/work-orders/board/open?cursor=forged'), 'getWorkOrderBoardColumn', 422);
});
