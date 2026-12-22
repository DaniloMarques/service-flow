<?php

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Customers\Contracts\CustomerOrderGuard;
use App\Modules\Customers\Models\Customer;
use App\Modules\Customers\Support\NoCustomerOrders;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Tests\Support\Browser;
use Tests\Support\OpenApiContract;
use Tests\Support\ResetValkey;
use Tests\Support\SignedIn;
use Tests\Support\Tenants;

// The permission of each route by role (BR-PER-03, BR-PER-06, BR-PER-09, BR-PER-12), the Policy behind it, and the port to the orders
// (CustomerOrderGuard) with the archive refused while a customer has a non-terminal order (AC-CUS-09-01, BR-CUS-12).

uses(DatabaseTransactions::class);

beforeEach(function (): void {
    ResetValkey::sessionsAndLimits();
    $this->a = Tenants::create('Empresa A');
    foreach (['administrator', 'dispatcher', 'technician'] as $role) {
        $this->a->addMember($role);
    }
});

/** The 19 operations that the module implements, with the permission each one asks for. */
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

test('AC-CUS-09-01 (BR-CUS-12): with a non-terminal order the archive is a 409 with the list of the orders, and the customer is not archived', function (): void {
    $owner = SignedIn::as($this, $this->a, 'owner');
    $id = $owner->post('/api/v1/customers', ['type' => 'company', 'name' => 'Condomínio Aurora', 'email' => 'a@example.test'])->json('data.id');
    $orders = [['id' => (string) Str::uuid7(), 'number' => 'OS-2026-000123', 'status' => 'in_progress'], ['id' => (string) Str::uuid7(), 'number' => 'OS-2026-000118', 'status' => 'completed']];
    app()->instance(CustomerOrderGuard::class, new class($orders, $id) implements CustomerOrderGuard
    {
        public function __construct(private array $orders, private string $customerId) {}

        public function blocking(string $customerId): array
        {
            return $customerId === $this->customerId ? ['orders' => $this->orders, 'total' => count($this->orders)] : ['orders' => [], 'total' => 0];
        }

        public function activeCounts(array $customerIds): array
        {
            return in_array($this->customerId, $customerIds, true) ? [$this->customerId => 1] : [];
        }
    });

    $blocked = $owner->post("/api/v1/customers/$id/archive");

    $blocked->assertStatus(409)->assertJsonPath('code', 'customer_has_open_orders')->assertJsonPath('blocking_orders_total', 2)
        ->assertJsonPath('blocking_orders.0.number', 'OS-2026-000123')->assertJsonPath('blocking_orders.1.status', 'completed');
    OpenApiContract::assertOperation($blocked, 'archiveCustomer', 409);
    $this->a->run(fn () => expect(Customer::query()->whereKey($id)->exists())->toBeTrue()->and(AuditLog::query()->where('event_type', 'customer.archived')->count())->toBe(0));

    // the count of the list and of the detail comes from the same port
    expect($owner->get('/api/v1/customers')->json('data.0.active_orders_count'))->toBe(1)
        ->and($owner->get("/api/v1/customers/$id")->json('data.active_orders_count'))->toBe(1);

    // once the orders are over the archive goes through
    app()->instance(CustomerOrderGuard::class, new NoCustomerOrders);
    $owner->post("/api/v1/customers/$id/archive")->assertNoContent();
    $this->a->run(fn () => expect(Customer::query()->whereKey($id)->exists())->toBeFalse()->and(Customer::withTrashed()->whereKey($id)->exists())->toBeTrue());
});

test('the port is bound to the implementation without orders until the real one is bound', function (): void {
    expect(app(CustomerOrderGuard::class))->toBeInstanceOf(NoCustomerOrders::class)
        ->and(app(CustomerOrderGuard::class)->blocking((string) Str::uuid7()))->toBe(['orders' => [], 'total' => 0])
        ->and(app(CustomerOrderGuard::class)->activeCounts([(string) Str::uuid7()]))->toBe([]);
});

test('GET /customers/{id}/work-orders is not implemented yet: it is the only customer operation that stays in the list of the orders package', function (): void {
    $notImplemented = require base_path('tests/Support/openapi-not-implemented.php');
    $customers = array_values(array_filter($notImplemented, fn (string $operation): bool => str_contains(strtolower($operation), 'customer')));

    expect($customers)->toBe(['listCustomerWorkOrders']);
    SignedIn::as($this, $this->a, 'owner')->get('/api/v1/customers/'.Str::uuid7().'/work-orders')->assertNotFound();
});
