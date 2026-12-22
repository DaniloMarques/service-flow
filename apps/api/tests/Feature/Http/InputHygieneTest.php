<?php

use App\Modules\Customers\Models\Customer;
use App\Modules\Customers\Models\CustomerAsset;
use App\Modules\Identity\Models\Invitation;
use App\Modules\WorkOrders\Models\WorkOrder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Support\Orders;
use Tests\Support\ResetValkey;
use Tests\Support\SignedIn;
use Tests\Support\Tenants;

// what the API refuses before it reaches the database. A NUL byte or bytes that are not UTF-8 are a 422
// `invalid_format` (never a 500, never a value stored shorter than the one that was validated), `sort` is checked as a type, a date
// has a floor, and a write route validates only its BODY: the document of a search and the fields of a write are ignored in the query.

uses(DatabaseTransactions::class);

beforeEach(function (): void {
    ResetValkey::sessionsAndLimits();
    $this->a = Tenants::create('Empresa A');
    $this->owner = SignedIn::as($this, $this->a, 'owner');
    $this->customer = (string) $this->owner->post('/api/v1/customers', ['type' => 'individual', 'name' => 'Maria Souza', 'phone' => '11988887777', 'document' => '529.982.247-25'])->json('data.id');
});

dataset('lists', [
    'customers' => '/api/v1/customers',
    'services' => '/api/v1/services',
    'service categories' => '/api/v1/service-categories',
    'technicians' => '/api/v1/technicians',
    'users' => '/api/v1/users',
    'invitations' => '/api/v1/invitations',
    'work orders' => '/api/v1/work-orders',
]);

test('sort[]=name and every other filter given as a list is a 422 on the lists, never a 500', function (string $uri): void {
    foreach (['sort[]=name', 'sort[a]=name', 'page[]=1', 'per_page[]=10', 'search[]=ab', 'include_archived[]=true', 'status[]=active', 'role[]=owner', 'type[]=company', 'category_id[]=x'] as $query) {
        $status = $this->owner->get("$uri?$query")->getStatusCode();
        expect($status)->toBeIn([200, 422], "$uri?$query")->and($status)->not->toBe(500);
    }
    $this->owner->get("$uri?sort[]=name")->assertStatus(422)->assertJsonPath('errors.sort.0.code', fn ($code) => is_string($code));
})->with('lists');

test('a search with bytes that are not UTF-8 or with a NUL is a 422 invalid_format on every list that has one', function (string $uri): void {
    foreach (['%ff%fe', 'a%00b', '%c3%28'] as $text) {
        $response = $this->owner->get("$uri?search=$text");
        if ($response->getStatusCode() === 200) {
            // the list has no `search` filter: the parameter is ignored, as the lists ignore what they do not know
            expect($uri)->toBeIn(['/api/v1/service-categories']);

            continue;
        }
        $response->assertStatus(422)->assertJsonPath('errors.search.0.code', 'invalid_format');
    }
})->with('lists');

test('a NUL byte or a byte that is not UTF-8 in the body is a 422 invalid_format on the field, and nothing is stored cut', function (): void {
    $before = $this->a->run(fn () => Customer::query()->count());

    $created = $this->owner->post('/api/v1/customers', ['type' => 'company', 'name' => "R1\u{0000}nul", 'email' => 'nul@example.test']);
    $created->assertStatus(422)->assertJsonPath('errors.name.0.code', 'invalid_format');
    $this->owner->post('/api/v1/customers', ['type' => 'company', 'name' => 'Empresa', 'internal_notes' => "a\u{0000}b"])->assertStatus(422)->assertJsonPath('errors.internal_notes.0.code', 'invalid_format');
    $this->owner->raw('POST', '/api/v1/customers', "{\"type\":\"company\",\"name\":\"Caf\xe9 sem utf8\"}", 'application/json')->assertStatus(422);
    $this->owner->patch("/api/v1/customers/$this->customer", ['name' => "Maria\u{0000}Souza"])->assertStatus(422)->assertJsonPath('errors.name.0.code', 'invalid_format');
    $this->owner->patch('/api/v1/companies/current', ['name' => "Empresa\u{0000}A"])->assertStatus(422)->assertJsonPath('errors.name.0.code', 'invalid_format');
    $this->owner->post('/api/v1/invitations', ['email' => "a\u{0000}@example.test", 'role_key' => 'technician'])->assertStatus(422);
    $this->owner->post('/api/v1/service-categories', ['name' => "Eletri\u{0000}ca"])->assertStatus(422)->assertJsonPath('errors.name.0.code', 'invalid_format');
    $this->owner->post('/api/v1/customers', ['type' => 'company', 'name' => 'Com contato', 'contacts' => [['name' => "An\u{0000}a"]]])->assertStatus(422);

    expect($this->a->run(fn () => Customer::query()->count()))->toBe($before)
        ->and($this->a->run(fn () => Invitation::query()->count()))->toBe(0)
        ->and($this->a->run(fn () => Customer::query()->where('name', 'like', 'R1%')->count()))->toBe(0);
});

test('the name of a field of a list is the dotted path of the item', function (): void {
    $user = $this->a->addMember('technician');

    $response = $this->owner->post('/api/v1/technicians', ['user_id' => (string) $user->getKey(), 'specialties' => ['Split', "Chil\u{0000}ler"]]);

    $response->assertStatus(422)->assertJsonPath('errors', fn ($errors) => array_key_exists('specialties.1', (array) $errors) && $errors['specialties.1'][0]['code'] === 'invalid_format');
});

test('installed_on has a floor and a ceiling: year 0 and the year 1899 are a 422 out_of_range, a real date is accepted; the PATCH has the same rule', function (): void {
    foreach (['0000-01-01', '1899-12-31', '2101-01-01', '9999-12-31'] as $date) {
        $this->owner->post("/api/v1/customers/$this->customer/assets", ['asset_type' => 'Split', 'installed_on' => $date])->assertStatus(422)->assertJsonPath('errors.installed_on.0.code', 'out_of_range');
    }
    $this->owner->post("/api/v1/customers/$this->customer/assets", ['asset_type' => 'Split', 'installed_on' => '2026-02-31'])->assertStatus(422)->assertJsonPath('errors.installed_on.0.code', 'invalid_format');
    $this->owner->post("/api/v1/customers/$this->customer/assets", ['asset_type' => 'Split', 'installed_on' => '1900-01-01'])->assertCreated();
    $id = (string) $this->owner->post("/api/v1/customers/$this->customer/assets", ['asset_type' => 'Chiller', 'installed_on' => '2026-12-22'])->assertCreated()->json('data.id');
    $this->owner->patch("/api/v1/customers/$this->customer/assets/$id", ['installed_on' => '0000-01-01'])->assertStatus(422)->assertJsonPath('errors.installed_on.0.code', 'out_of_range');

    expect($this->a->run(fn () => CustomerAsset::query()->count()))->toBe(2);
});

test('a write route validates only the body: the document of the search and the fields of a write sent in the query are not read', function (): void {
    // the contract says the document is never in the URL: with an empty body there is no document, whatever the query says
    $this->owner->post('/api/v1/customers/search?document=529.982.247-25', [])->assertStatus(422)->assertJsonPath('errors.document.0.code', 'required');
    $this->owner->post('/api/v1/customers/search?document=529.982.247-25', ['document' => '000.000.000-00'])->assertStatus(422)->assertJsonPath('errors.document.0.code', 'document_invalid');

    // no field of a creation is read from the query
    $this->owner->post('/api/v1/customers?type=company&name=Pela+query', [])->assertStatus(422);
    $created = $this->owner->post('/api/v1/customers?email=query@example.test&phone=11911112222', ['type' => 'company', 'name' => 'Pelo corpo', 'email' => 'corpo@example.test']);
    $created->assertCreated()->assertJsonPath('data.email', 'corpo@example.test')->assertJsonPath('data.phone', null);
    $this->owner->patch("/api/v1/customers/$this->customer?name=Pela+query", [])->assertStatus(422);
    $this->owner->patch("/api/v1/customers/$this->customer?name=Pela+query", ['phone' => '11977776666'])->assertOk()->assertJsonPath('data.name', 'Maria Souza');
    $this->owner->post('/api/v1/invitations?email=q@example.test&role_key=technician', [])->assertStatus(422);
    $this->owner->post('/api/v1/service-categories?name=Pela+query', [])->assertStatus(422);

    expect($this->a->run(fn () => Customer::query()->where('name', 'like', '%query%')->count()))->toBe(0);
});

test('the one write route that takes its query keeps it: the contact that becomes the primary one', function (): void {
    $first = (string) $this->owner->post("/api/v1/customers/$this->customer/contacts", ['name' => 'Ana', 'phone' => '11911112222', 'is_primary' => true])->json('data.id');
    $second = (string) $this->owner->post("/api/v1/customers/$this->customer/contacts", ['name' => 'Bia', 'phone' => '11933334444'])->json('data.id');

    $this->owner->delete("/api/v1/customers/$this->customer/contacts/$first?new_primary_contact_id=$second")->assertNoContent();

    expect($this->owner->get("/api/v1/customers/$this->customer/contacts")->json('data.0.id'))->toBe($second)
        ->and($this->owner->get("/api/v1/customers/$this->customer/contacts")->json('data.0.is_primary'))->toBeTrue();
});

test('errors of a 422 is always an object, also when the body is not an object', function (): void {
    $response = $this->owner->raw('PATCH', '/api/v1/companies/current', '"x"', 'application/json');

    $response->assertStatus(422);
    expect(json_decode((string) $response->getContent())->errors)->toBeObject();
});

test('the hostile values of every filter of the lists of orders, the board and the two histories are a 422 or a plain answer, never a 500', function (): void {
    $fx = Orders::fixtures($this->a);
    $tech = Orders::technician($this->a);
    Orders::inStatus($this->a, $fx, 'assigned', $tech);
    $hostile = ['%00', 'a%00b', '%ff%fe', '%c3%28', '1e30', '99999999999999999999999999', '-1', '-99999999999999999999', '[]', '{}', '0000-01-01', '9999-12-31', '%27%20or%201%3D1', '%25', '%5C', 'null', 'true', str_repeat('a', 600)];
    $routes = [
        '/api/v1/work-orders' => ['search', 'status', 'priority', 'technician_id', 'customer_id', 'service_id', 'view', 'sort', 'page', 'per_page', 'completed_from', 'completed_to'],
        '/api/v1/work-orders/board' => ['search', 'priority', 'technician_id', 'customer_id', 'service_id', 'include_closed', 'limit'],
        '/api/v1/work-orders/board/open' => ['search', 'priority', 'technician_id', 'customer_id', 'service_id', 'limit', 'cursor'],
        "/api/v1/customers/{$fx['customer']}/work-orders" => ['search', 'status', 'priority', 'technician_id', 'service_id', 'sort', 'page', 'per_page'],
        "/api/v1/technicians/$tech/work-orders" => ['relation', 'status', 'sort', 'page', 'per_page'],
    ];

    $failures = [];
    foreach ($routes as $uri => $fields) {
        foreach ($fields as $field) {
            foreach ($hostile as $value) {
                $status = $this->owner->get("$uri?$field=$value")->getStatusCode();
                if ($status >= 500) {
                    $failures[] = "$uri?$field=$value: $status";
                }
            }
            $status = $this->owner->get("$uri?{$field}[]=x&{$field}[a]=y")->getStatusCode();
            if ($status >= 500) {
                $failures[] = "$uri?{$field}[]: $status";
            }
        }
    }

    expect($failures)->toBe([]);
});

test('the Idempotency-Key of the creation of an order, hostile, is a 422 on the header and nothing is created', function (): void {
    $fx = Orders::fixtures($this->a);
    $body = Orders::body($fx);

    foreach ([str_repeat('k', 256), "key\x00nul", 'with space', "tab\tkey", 'acentuação'] as $key) {
        $response = $this->owner->post('/api/v1/work-orders', $body, ['Idempotency-Key' => $key]);
        expect($response->getStatusCode())->toBe(422, $key);
    }
    expect($this->a->run(fn () => WorkOrder::query()->count()))->toBe(0);
});
