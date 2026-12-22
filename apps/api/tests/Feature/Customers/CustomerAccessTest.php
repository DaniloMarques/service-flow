<?php

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Customers\Contracts\CustomerOrderGuard;
use App\Modules\Customers\Models\Customer;
use App\Modules\Tenancy\TenantContext;
use App\Modules\WorkOrders\Support\OrdersOfCustomers;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Tests\Support\Browser;
use Tests\Support\Flow;
use Tests\Support\OpenApiContract;
use Tests\Support\Orders;
use Tests\Support\ResetValkey;
use Tests\Support\SignedIn;
use Tests\Support\Tenants;

// The permission of each route by role (BR-PER-03, BR-PER-06, BR-PER-09, BR-PER-12), the Policy behind it, and the port to the orders
// (CustomerOrderGuard) with the archive refused while a customer has a non-terminal order (the real orders) (AC-CUS-09-01, BR-CUS-12).

uses(DatabaseTransactions::class);

beforeEach(function (): void {
    ResetValkey::sessionsAndLimits();
    $this->a = Tenants::create('Empresa A');
    foreach (['administrator', 'dispatcher', 'technician'] as $role) {
        $this->a->addMember($role);
    }
});

/** The 20 operations of the customers (19 and the history of the orders), with the permission each one asks for. */
function customerRoutes(): array
{
    $c = (string) Str::uuid7();
    $p = (string) Str::uuid7();
    $contact = ['name' => 'X', 'email' => 'x@example.test'];

    return [
        'listCustomers' => ['customers.view', 'get', '/customers', []],
        'searchCustomersByDocument' => ['customers.view', 'post', '/customers/search', ['document' => '529.982.247-25']],
        'getCustomer' => ['customers.view', 'get', "/customers/$c", []],
        'listCustomerContacts' => ['customers.view', 'get', "/customers/$c/contacts", []],
        'listCustomerAddresses' => ['customers.view', 'get', "/customers/$c/addresses", []],
        'listCustomerAssets' => ['customers.view', 'get', "/customers/$c/assets", []],
        'listCustomerWorkOrders' => ['customers.view', 'get', "/customers/$c/work-orders", []],
        'createCustomer' => ['customers.create', 'post', '/customers', ['type' => 'individual', 'name' => 'X', 'email' => 'x@example.test']],
        'updateCustomer' => ['customers.update', 'patch', "/customers/$c", ['name' => 'X']],
        'createCustomerContact' => ['customers.update', 'post', "/customers/$c/contacts", $contact],
        'updateCustomerContact' => ['customers.update', 'patch', "/customers/$c/contacts/$p", ['name' => 'X']],
        'deleteCustomerContact' => ['customers.update', 'delete', "/customers/$c/contacts/$p", []],
        'createCustomerAddress' => ['customers.update', 'post', "/customers/$c/addresses", ['label' => 'X', 'street' => 'R', 'city' => 'C', 'state' => 'SP', 'postal_code' => '01310100']],
        'updateCustomerAddress' => ['customers.update', 'patch', "/customers/$c/addresses/$p", ['label' => 'X']],
        'archiveCustomerAddress' => ['customers.update', 'post', "/customers/$c/addresses/$p/archive", []],
        'createCustomerAsset' => ['customers.assets', 'post', "/customers/$c/assets", ['asset_type' => 'Split']],
        'updateCustomerAsset' => ['customers.assets', 'patch', "/customers/$c/assets/$p", ['notes' => 'X']],
        'archiveCustomerAsset' => ['customers.assets', 'post', "/customers/$c/assets/$p/archive", []],
        'archiveCustomer' => ['customers.delete', 'post', "/customers/$c/archive", []],
        'revealCustomerDocument' => ['customers.view_sensitive', 'post', "/customers/$c/document/reveal", []],
    ];
}

test('BR-PER-03: every customer route asks for the permission of the contract, and each role gets 403 exactly where the matrix says (the id does not matter: the permission is checked first)', function (): void {
    $granted = [
        'owner' => ['customers.view', 'customers.create', 'customers.update', 'customers.delete', 'customers.assets', 'customers.view_sensitive'],
        'administrator' => ['customers.view', 'customers.create', 'customers.update', 'customers.delete', 'customers.assets', 'customers.view_sensitive'],
        'dispatcher' => ['customers.view', 'customers.create', 'customers.update', 'customers.assets'],
        'technician' => [],
    ];
    $routes = customerRoutes();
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

test('a request without a session is a 401 on every customer route', function (): void {
    $anonymous = new Browser($this);

    foreach (customerRoutes() as $operation => [, $method, $path, $body]) {
        $anonymous->{$method}('/api/v1'.$path, $body)->assertUnauthorized();
    }
});

test('the Policy is the second line: it answers with the permission of the role, so an Action called from elsewhere cannot skip the route', function (): void {
    $customer = $this->a->run(fn () => Customer::query()->create(['type' => 'company', 'name' => 'Aurora', 'email' => 'a@example.test', 'created_by' => $this->a->owner->getKey()]));
    $matrix = [
        'owner' => ['view' => true, 'update' => true, 'manageAssets' => true, 'archive' => true, 'revealDocument' => true],
        'administrator' => ['view' => true, 'update' => true, 'manageAssets' => true, 'archive' => true, 'revealDocument' => true],
        'dispatcher' => ['view' => true, 'update' => true, 'manageAssets' => true, 'archive' => false, 'revealDocument' => false],
        'technician' => ['view' => false, 'update' => false, 'manageAssets' => false, 'archive' => false, 'revealDocument' => false],
    ];

    foreach ($matrix as $role => $abilities) {
        $user = $role === 'owner' ? $this->a->owner : $this->a->addMember($role);
        app(TenantContext::class)->run($this->a->id(), function () use ($user, $customer, $abilities, $role): void {
            foreach ($abilities as $ability => $allowed) {
                expect(Gate::forUser($user)->allows($ability, $customer))->toBe($allowed, "$role may $ability");
            }
        }, (string) $user->getKey(), $role);
    }
});

test('AC-CUS-09-01 (BR-CUS-12): with a non-terminal order the archive is a 409 with the list of the orders, and the customer is not archived; the order that is done but not closed counts too', function (): void {
    $owner = SignedIn::as($this, $this->a, 'owner');
    $fx = Orders::fixtures($this->a);
    $tech = Orders::technician($this->a);
    $inProgress = Orders::inStatus($this->a, $fx, 'in_progress', $tech);
    $completed = Orders::inStatus($this->a, $fx, 'completed', $tech);
    $id = $fx['customer'];

    $blocked = $owner->post("/api/v1/customers/$id/archive");

    $blocked->assertStatus(409)->assertJsonPath('code', 'customer_has_open_orders')->assertJsonPath('blocking_orders_total', 2)
        ->assertJsonPath('blocking_orders.0.id', $completed)->assertJsonPath('blocking_orders.0.status', 'completed')->assertJsonPath('blocking_orders.1.id', $inProgress)->assertJsonPath('blocking_orders.1.status', 'in_progress');
    expect($blocked->json('blocking_orders.0.number'))->toMatch('/^OS-\d{4}-\d{6}$/');
    OpenApiContract::assertOperation($blocked, 'archiveCustomer', 409);
    $this->a->run(fn () => expect(Customer::query()->whereKey($id)->exists())->toBeTrue()->and(AuditLog::query()->where('event_type', 'customer.archived')->count())->toBe(0));

    // the count of the list and of the detail is the orders from `open` to `waiting`: the completed one is not "active" there
    expect($owner->get('/api/v1/customers')->json('data.0.active_orders_count'))->toBe(1)
        ->and($owner->get("/api/v1/customers/$id")->json('data.active_orders_count'))->toBe(1);

    // closed and cancelled orders do not stop it: once the orders are over the archive goes through
    // the work is done by the real workflow: the order in progress is cancelled and the completed one is closed
    Flow::do($this->a, $inProgress, 'cancel');
    Flow::do($this->a, $completed, 'close');
    $owner->post("/api/v1/customers/$id/archive")->assertNoContent();
    $this->a->run(fn () => expect(Customer::query()->whereKey($id)->exists())->toBeFalse()->and(Customer::withTrashed()->whereKey($id)->exists())->toBeTrue());
});

test('the port is bound to the real orders: the blocking list and the counts come from work_orders, and a customer with no order is not blocked', function (): void {
    $fx = Orders::fixtures($this->a);
    $guard = app(CustomerOrderGuard::class);
    Orders::inStatus($this->a, $fx, 'open');
    Orders::inStatus($this->a, $fx, 'waiting', Orders::technician($this->a));
    Orders::inStatus($this->a, $fx, 'cancelled');

    $this->a->run(function () use ($guard, $fx): void {
        expect($guard)->toBeInstanceOf(OrdersOfCustomers::class)
            ->and($guard->blocking((string) Str::uuid7()))->toBe(['orders' => [], 'total' => 0])
            ->and($guard->activeCounts([(string) Str::uuid7()]))->toBe([])
            ->and($guard->blocking($fx['customer'])['total'])->toBe(2)
            ->and($guard->activeCounts([$fx['customer']]))->toBe([$fx['customer'] => 2]);
    });
});

test('AC-CUS-09-02: the archive of a customer of another company is a 404, and the orders of the other company are not counted', function (): void {
    $b = Tenants::create('Empresa B');
    $fxB = Orders::fixtures($b);
    Orders::create($b, $fxB);
    $fx = Orders::fixtures($this->a);

    // the customer of A has no order: it is archived although B has an order for a customer of its own
    SignedIn::as($this, $this->a, 'owner')->post("/api/v1/customers/{$fx['customer']}/archive")->assertNoContent();
    SignedIn::as($this, $this->a, 'owner')->post("/api/v1/customers/{$fxB['customer']}/archive")->assertNotFound();
});
