<?php

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Customers\Models\CustomerAddress;
use App\Modules\Customers\Models\CustomerAsset;
use App\Modules\Customers\Models\CustomerContact;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\OpenApiContract;
use Tests\Support\ResetValkey;
use Tests\Support\SignedIn;
use Tests\Support\Tenants;

// US-CUS-05 (AC-CUS-05-01, 02), US-CUS-06 (AC-CUS-06-01, 02) and US-CUS-07 (AC-CUS-07-01..03): contacts with a single primary,
// addresses with a single primary, equipment with a serial number that is unique per customer, and the isolation of the parts.

uses(DatabaseTransactions::class);

beforeEach(function (): void {
    ResetValkey::sessionsAndLimits();
    $this->a = Tenants::create('Empresa A');
    $this->b = Tenants::create('Empresa B');
    $this->owner = SignedIn::as($this, $this->a, 'owner');
    $this->customer = $this->owner->post('/api/v1/customers', ['type' => 'company', 'name' => 'Condomínio Aurora', 'email' => 'aurora@example.test'])->json('data.id');
    $this->customerOfB = SignedIn::as($this, $this->b, 'owner')->post('/api/v1/customers', ['type' => 'company', 'name' => 'Cliente da B', 'email' => 'b@example.test'])->json('data.id');
});

function partContact(object $test, string $name, array $extra = [], ?string $customer = null, ?object $browser = null): array
{
    $response = ($browser ?? $test->owner)->post('/api/v1/customers/'.($customer ?? $test->customer).'/contacts', ['name' => $name, 'email' => Str::slug($name).'@example.test', ...$extra]);
    $response->assertCreated();

    return $response->json('data');
}

function partAddress(object $test, array $extra = [], ?string $customer = null, ?object $browser = null): array
{
    $response = ($browser ?? $test->owner)->post('/api/v1/customers/'.($customer ?? $test->customer).'/addresses', ['label' => 'Sede', 'street' => 'Rua das Flores', 'city' => 'São Paulo', 'state' => 'SP', 'postal_code' => '01310-100', ...$extra]);
    $response->assertCreated();

    return $response->json('data');
}

/** @return list<string> the names of the contacts that are primary, read from the database */
function primaryContacts(object $test): array
{
    return $test->a->run(fn () => CustomerContact::query()->where('customer_id', $test->customer)->where('is_primary', true)->pluck('name')->all());
}

test('AC-CUS-05-01: the first contact is the primary one and marking another moves the place, leaving exactly one', function (): void {
    $ana = partContact($this, 'Ana');
    $beto = partContact($this, 'Beto');

    expect($ana['is_primary'])->toBeTrue()->and($beto['is_primary'])->toBeFalse()->and(primaryContacts($this))->toBe(['Ana']);

    $response = $this->owner->patch("/api/v1/customers/$this->customer/contacts/{$beto['id']}", ['is_primary' => true]);
    $response->assertOk()->assertJsonPath('data.is_primary', true);
    OpenApiContract::assertOperation($response, 'updateCustomerContact');
    expect(primaryContacts($this))->toBe(['Beto']);

    $third = partContact($this, 'Carla', ['is_primary' => true]);
    expect($third['is_primary'])->toBeTrue()->and(primaryContacts($this))->toBe(['Carla']);

    $list = $this->owner->get("/api/v1/customers/$this->customer/contacts");
    $list->assertOk()->assertJsonPath('data.0.name', 'Carla')->assertJsonPath('meta.total', 3);
    OpenApiContract::assertOperation($list, 'listCustomerContacts');
});

test('a contact needs an e-mail or a phone, the e-mail is lower case and the phone is digits (BR-CUS-06)', function (): void {
    $bad = $this->owner->post("/api/v1/customers/$this->customer/contacts", ['name' => 'Sem meio']);
    $bad->assertStatus(422)->assertJsonPath('errors.email.0.code', 'contact_required');
    OpenApiContract::assertOperation($bad, 'createCustomerContact', 422);

    $ok = $this->owner->post("/api/v1/customers/$this->customer/contacts", ['name' => 'Com telefone', 'phone' => '(11) 98888-7777', 'email' => 'Helena@Example.test', 'role_title' => 'Síndica']);
    $ok->assertCreated()->assertJsonPath('data.email', 'helena@example.test')->assertJsonPath('data.phone', '5511988887777')->assertJsonPath('data.role_title', 'Síndica');
    OpenApiContract::assertOperation($ok, 'createCustomerContact');

    $id = $ok->json('data.id');
    $this->owner->patch("/api/v1/customers/$this->customer/contacts/$id", ['email' => null])->assertOk();
    $this->owner->patch("/api/v1/customers/$this->customer/contacts/$id", ['phone' => null])->assertStatus(422)->assertJsonPath('errors.email.0.code', 'contact_required');
    $this->owner->patch("/api/v1/customers/$this->customer/contacts/$id", [])->assertStatus(422);
});

test('AC-CUS-05-02: removing a contact archives it; the primary one needs a replacement unless it is the only one', function (): void {
    $ana = partContact($this, 'Ana');
    $beto = partContact($this, 'Beto');
    $carla = partContact($this, 'Carla');

    $unmark = $this->owner->patch("/api/v1/customers/$this->customer/contacts/{$ana['id']}", ['is_primary' => false]);
    $unmark->assertStatus(422)->assertJsonPath('errors.is_primary.0.code', 'primary_required');
    OpenApiContract::assertOperation($unmark, 'updateCustomerContact', 422);

    $without = $this->owner->delete("/api/v1/customers/$this->customer/contacts/{$ana['id']}");
    $without->assertStatus(422)->assertJsonPath('errors.new_primary_contact_id.0.code', 'primary_replacement_required');
    OpenApiContract::assertOperation($without, 'deleteCustomerContact', 422);

    $this->owner->delete("/api/v1/customers/$this->customer/contacts/{$ana['id']}?new_primary_contact_id=".Str::uuid7())->assertStatus(422)->assertJsonPath('errors.new_primary_contact_id.0.code', 'invalid_reference');
    $this->owner->delete("/api/v1/customers/$this->customer/contacts/{$ana['id']}?new_primary_contact_id={$ana['id']}")->assertStatus(422);
    $this->owner->delete("/api/v1/customers/$this->customer/contacts/{$ana['id']}?new_primary_contact_id=not-a-uuid")->assertStatus(422);

    $done = $this->owner->delete("/api/v1/customers/$this->customer/contacts/{$ana['id']}?new_primary_contact_id={$beto['id']}");
    $done->assertNoContent();
    OpenApiContract::assertOperation($done, 'deleteCustomerContact');
    expect(primaryContacts($this))->toBe(['Beto']);

    // a contact that is not the primary one goes without a replacement
    $this->owner->delete("/api/v1/customers/$this->customer/contacts/{$carla['id']}")->assertNoContent();
    $this->owner->get("/api/v1/customers/$this->customer/contacts/{$carla['id']}")->assertStatus(405);
    expect($this->owner->get("/api/v1/customers/$this->customer")->json('data.contacts.*.name'))->toBe(['Beto']);

    // the only contact may go: the customer is left with none
    $this->owner->delete("/api/v1/customers/$this->customer/contacts/{$beto['id']}")->assertNoContent();
    expect($this->owner->get("/api/v1/customers/$this->customer/contacts")->json('data'))->toBe([]);

    // the rows are archived, not deleted (an order may point at them, BR-CUS-13), and archived twice is a 404
    $this->a->run(fn () => expect(CustomerContact::withTrashed()->where('customer_id', $this->customer)->count())->toBe(3)->and(CustomerContact::query()->count())->toBe(0));
    $this->owner->delete("/api/v1/customers/$this->customer/contacts/{$beto['id']}")->assertNotFound();
});

test('AC-CUS-06-01: the validation of an address, the UF with two capital letters and the CEP with eight digits', function (string $postalCode, string $state, int $status): void {
    $response = $this->owner->post("/api/v1/customers/$this->customer/addresses", ['label' => 'Sede', 'street' => 'Av. Paulista', 'city' => 'São Paulo', 'state' => $state, 'postal_code' => $postalCode]);

    $response->assertStatus($status);
    OpenApiContract::assertOperation($response, 'createCustomerAddress', $status);
    if ($status === 201) {
        $response->assertJsonPath('data.postal_code', '01310100')->assertJsonPath('data.country', 'BR')->assertJsonPath('data.is_primary', false);
    }
})->with([
    'a valid address' => ['01310100', 'SP', 201],
    'a CEP with the mask' => ['01310-100', 'SP', 201],
    'a short CEP' => ['1310', 'SP', 422],
    'a short UF' => ['01310100', 'S', 422],
    'a UF in lower case' => ['01310100', 'sp', 422],
    'a CEP of letters' => ['ABCDEFGH', 'SP', 422],
]);

test('AC-CUS-06-02: only one address is primary, and archiving an address leaves the customer with no primary one', function (): void {
    $first = partAddress($this, ['label' => 'Sede', 'is_primary' => true]);
    $second = partAddress($this, ['label' => 'Filial', 'city' => 'Campinas', 'is_primary' => true]);

    $primaries = fn (): array => $this->a->run(fn () => CustomerAddress::query()->where('customer_id', $this->customer)->where('is_primary', true)->pluck('label')->all());
    expect($primaries())->toBe(['Filial'])->and($this->owner->get("/api/v1/customers/$this->customer")->json('data.primary_city'))->toBe('Campinas');

    $moved = $this->owner->patch("/api/v1/customers/$this->customer/addresses/{$first['id']}", ['is_primary' => true, 'complement' => 'Sala 3']);
    $moved->assertOk()->assertJsonPath('data.complement', 'Sala 3');
    OpenApiContract::assertOperation($moved, 'updateCustomerAddress');
    expect($primaries())->toBe(['Sede']);

    $archive = $this->owner->post("/api/v1/customers/$this->customer/addresses/{$first['id']}/archive");
    $archive->assertNoContent();
    OpenApiContract::assertOperation($archive, 'archiveCustomerAddress');
    expect($primaries())->toBe([])->and($this->owner->get("/api/v1/customers/$this->customer")->json('data.primary_city'))->toBeNull();
    $this->owner->post("/api/v1/customers/$this->customer/addresses/{$first['id']}/archive")->assertNotFound();

    $list = $this->owner->get("/api/v1/customers/$this->customer/addresses");
    $list->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $second['id']);
    OpenApiContract::assertOperation($list, 'listCustomerAddresses');
    $this->a->run(fn () => expect(CustomerAddress::withTrashed()->where('customer_id', $this->customer)->count())->toBe(2));
});

test('AC-CUS-07-01 and AC-CUS-07-03: the dispatcher registers equipment, the technician cannot', function (): void {
    $body = ['asset_type' => 'Split 18000 BTU', 'brand' => 'Acme', 'model' => 'X1', 'serial_number' => 'SN-001', 'installed_on' => '2025-03-14'];

    $created = SignedIn::as($this, $this->a, 'dispatcher')->post("/api/v1/customers/$this->customer/assets", $body);
    $created->assertCreated()->assertJsonPath('data.customer_id', $this->customer)->assertJsonPath('data.serial_number', 'SN-001')->assertJsonPath('data.installed_on', '2025-03-14');
    OpenApiContract::assertOperation($created, 'createCustomerAsset');

    $denied = SignedIn::as($this, $this->a, 'technician')->post("/api/v1/customers/$this->customer/assets", $body);
    $denied->assertForbidden();
    OpenApiContract::assertOperation($denied, 'createCustomerAsset', 403);
    $this->owner->post("/api/v1/customers/$this->customer/assets", ['asset_type' => 'Split', 'installed_on' => '14/03/2025'])->assertStatus(422)->assertJsonPath('errors.installed_on.0.code', 'invalid_format');

    $update = $this->owner->patch("/api/v1/customers/$this->customer/assets/{$created->json('data.id')}", ['model' => 'X2', 'notes' => 'Trocar o filtro.']);
    $update->assertOk()->assertJsonPath('data.model', 'X2')->assertJsonPath('data.brand', 'Acme');
    OpenApiContract::assertOperation($update, 'updateCustomerAsset');
});

test('AC-CUS-07-02 (BR-CUS-10): the serial number is unique per customer whatever its case, free in another customer, and free again once archived', function (): void {
    $first = $this->owner->post("/api/v1/customers/$this->customer/assets", ['asset_type' => 'Split', 'serial_number' => 'SN-001']);
    $first->assertCreated();

    $duplicate = $this->owner->post("/api/v1/customers/$this->customer/assets", ['asset_type' => 'Split', 'serial_number' => 'sn-001']);
    $duplicate->assertStatus(409)->assertJsonPath('code', 'asset_serial_duplicate');
    OpenApiContract::assertOperation($duplicate, 'createCustomerAsset', 409);

    $maria = $this->owner->post('/api/v1/customers', ['type' => 'individual', 'name' => 'Maria Souza', 'email' => 'maria@example.test'])->json('data.id');
    $this->owner->post("/api/v1/customers/$maria/assets", ['asset_type' => 'Split', 'serial_number' => 'SN-001'])->assertCreated();

    $second = $this->owner->post("/api/v1/customers/$this->customer/assets", ['asset_type' => 'Split', 'serial_number' => 'SN-002'])->json('data.id');
    $clash = $this->owner->patch("/api/v1/customers/$this->customer/assets/$second", ['serial_number' => 'Sn-001']);
    $clash->assertStatus(409)->assertJsonPath('code', 'asset_serial_duplicate');
    OpenApiContract::assertOperation($clash, 'updateCustomerAsset', 409);
    $this->owner->patch("/api/v1/customers/$this->customer/assets/$second", ['serial_number' => 'SN-002', 'notes' => 'o mesmo serial do próprio equipamento'])->assertOk();

    // several equipment without a serial number are fine
    $this->owner->post("/api/v1/customers/$this->customer/assets", ['asset_type' => 'Bomba'])->assertCreated();
    $this->owner->post("/api/v1/customers/$this->customer/assets", ['asset_type' => 'Bomba', 'serial_number' => ''])->assertCreated();

    $archive = $this->owner->post("/api/v1/customers/$this->customer/assets/{$first->json('data.id')}/archive");
    $archive->assertNoContent();
    OpenApiContract::assertOperation($archive, 'archiveCustomerAsset');
    $this->owner->post("/api/v1/customers/$this->customer/assets", ['asset_type' => 'Split', 'serial_number' => 'SN-001'])->assertCreated();
    $this->a->run(fn () => expect(CustomerAsset::withTrashed()->where('customer_id', $this->customer)->count())->toBe(5)->and(CustomerAsset::query()->where('customer_id', $this->customer)->count())->toBe(4));
    $list = $this->owner->get("/api/v1/customers/$this->customer/assets");
    OpenApiContract::assertOperation($list, 'listCustomerAssets');
    expect($list->json('meta.total'))->toBe(4);
});

test('BR-CUS-10 and BR-TEN-05: the installation address is an address of the same customer, never one of another customer or company', function (): void {
    $mine = partAddress($this);
    $ofOther = partAddress($this, [], $this->owner->post('/api/v1/customers', ['type' => 'individual', 'name' => 'Maria', 'email' => 'm@example.test'])->json('data.id'));
    $ofB = partAddress($this, [], $this->customerOfB, SignedIn::as($this, $this->b, 'owner'));

    $ok = $this->owner->post("/api/v1/customers/$this->customer/assets", ['asset_type' => 'Split', 'installation_address_id' => $mine['id']]);
    $ok->assertCreated()->assertJsonPath('data.installation_address_id', $mine['id']);

    foreach ([$ofOther['id'], $ofB['id'], (string) Str::uuid7()] as $address) {
        $refused = $this->owner->post("/api/v1/customers/$this->customer/assets", ['asset_type' => 'Split', 'installation_address_id' => $address]);
        $refused->assertStatus(422)->assertJsonPath('errors.installation_address_id.0.code', 'invalid_reference');
        OpenApiContract::assertOperation($refused, 'createCustomerAsset', 422);
        $this->owner->patch("/api/v1/customers/$this->customer/assets/{$ok->json('data.id')}", ['installation_address_id' => $address])->assertStatus(422);
    }
    $this->owner->post("/api/v1/customers/$this->customer/assets", ['asset_type' => 'Split', 'installation_address_id' => 'not-a-uuid'])->assertStatus(422);

    // the composite foreign key says the same when the application is bypassed
    $this->a->run(fn () => expect(fn () => DB::insert('insert into customer_assets (company_id, customer_id, asset_type, installation_address_id) values (?, ?, ?, ?)', [$this->a->id(), $this->customer, 'Split', $ofOther['id']]))
        ->toThrow(QueryException::class));
});

test('the parts are closed schemas: company_id, customer_id or any column is a 422 field_not_allowed', function (): void {
    foreach ([
        ['/contacts', ['name' => 'Ana', 'email' => 'a@example.test']],
        ['/addresses', ['label' => 'Sede', 'street' => 'Rua', 'city' => 'Cidade', 'state' => 'SP', 'postal_code' => '01310100']],
        ['/assets', ['asset_type' => 'Split']],
    ] as [$path, $body]) {
        foreach (['company_id' => $this->b->id(), 'customer_id' => $this->customerOfB, 'id' => (string) Str::uuid7(), 'deleted_at' => null] as $field => $value) {
            $this->owner->post("/api/v1/customers/$this->customer$path", [...$body, $field => $value])->assertStatus(422)->assertJsonPath("errors.$field.0.code", 'field_not_allowed');
        }
    }
    $this->a->run(fn () => expect(CustomerContact::withTrashed()->count() + CustomerAddress::withTrashed()->count() + CustomerAsset::withTrashed()->count())->toBe(0));
});

test('US-SEC-03: every route with an id answers 404 for the customer or the part of B, and a part of the other customer of A is a 404 too', function (): void {
    $contactOfB = partContact($this, 'Contato da B', [], $this->customerOfB, SignedIn::as($this, $this->b, 'owner'));
    $contact = partContact($this, 'Ana');
    $address = partAddress($this);
    $asset = $this->owner->post("/api/v1/customers/$this->customer/assets", ['asset_type' => 'Split'])->json('data.id');
    $other = $this->owner->post('/api/v1/customers', ['type' => 'individual', 'name' => 'Maria', 'email' => 'm@example.test'])->json('data.id');
    $unknown = (string) Str::uuid7();

    $contactBody = ['name' => 'X', 'email' => 'x@example.test'];
    $addressBody = ['label' => 'X', 'street' => 'Rua', 'city' => 'Cidade', 'state' => 'SP', 'postal_code' => '01310100'];
    $routes = [
        // the customer of B, with a part that does not matter
        ['listCustomerContacts', 'get', "/customers/$this->customerOfB/contacts", []],
        ['createCustomerContact', 'post', "/customers/$this->customerOfB/contacts", $contactBody],
        ['updateCustomerContact', 'patch', "/customers/$this->customerOfB/contacts/{$contactOfB['id']}", ['name' => 'Y']],
        ['deleteCustomerContact', 'delete', "/customers/$this->customerOfB/contacts/{$contactOfB['id']}", []],
        ['listCustomerAddresses', 'get', "/customers/$this->customerOfB/addresses", []],
        ['createCustomerAddress', 'post', "/customers/$this->customerOfB/addresses", $addressBody],
        ['updateCustomerAddress', 'patch', "/customers/$this->customerOfB/addresses/$unknown", ['label' => 'Y']],
        ['archiveCustomerAddress', 'post', "/customers/$this->customerOfB/addresses/$unknown/archive", []],
        ['listCustomerAssets', 'get', "/customers/$this->customerOfB/assets", []],
        ['createCustomerAsset', 'post', "/customers/$this->customerOfB/assets", ['asset_type' => 'Split']],
        ['updateCustomerAsset', 'patch', "/customers/$this->customerOfB/assets/$unknown", ['notes' => 'Y']],
        ['archiveCustomerAsset', 'post', "/customers/$this->customerOfB/assets/$unknown/archive", []],
        // the contact of B and the parts of another customer of A, under a customer of A
        ['updateCustomerContact', 'patch', "/customers/$this->customer/contacts/{$contactOfB['id']}", ['name' => 'Y']],
        ['deleteCustomerContact', 'delete', "/customers/$this->customer/contacts/{$contactOfB['id']}", []],
        ['updateCustomerContact', 'patch', "/customers/$other/contacts/{$contact['id']}", ['name' => 'Y']],
        ['updateCustomerAddress', 'patch', "/customers/$other/addresses/{$address['id']}", ['label' => 'Y']],
        ['archiveCustomerAddress', 'post', "/customers/$other/addresses/{$address['id']}/archive", []],
        ['updateCustomerAsset', 'patch', "/customers/$other/assets/$asset", ['notes' => 'Y']],
        ['archiveCustomerAsset', 'post', "/customers/$other/assets/$asset/archive", []],
        ['updateCustomerContact', 'patch', "/customers/$this->customer/contacts/not-a-uuid", ['name' => 'Y']],
    ];

    foreach ($routes as [$operation, $method, $path, $body]) {
        $response = $this->owner->{$method}('/api/v1'.$path, $body);
        $response->assertNotFound();
        OpenApiContract::assertOperation($response, $operation, 404);
    }
    $this->a->run(fn () => expect(CustomerContact::query()->count())->toBe(1)->and(CustomerContact::query()->value('name'))->toBe('Ana'));
});

test('the parts need the permission of the matrix: contacts and addresses customers.update, equipment customers.assets, lists customers.view', function (): void {
    $contact = partContact($this, 'Ana')['id'];
    $address = partAddress($this)['id'];
    $asset = $this->owner->post("/api/v1/customers/$this->customer/assets", ['asset_type' => 'Split'])->json('data.id');
    $technician = SignedIn::as($this, $this->a, 'technician');

    foreach ([
        ['get', '/contacts'], ['get', '/addresses'], ['get', '/assets'],
        ['post', '/contacts'], ['patch', "/contacts/$contact"], ['delete', "/contacts/$contact"],
        ['post', '/addresses'], ['patch', "/addresses/$address"], ['post', "/addresses/$address/archive"],
        ['post', '/assets'], ['patch', "/assets/$asset"], ['post', "/assets/$asset/archive"],
    ] as [$method, $path]) {
        $technician->{$method}("/api/v1/customers/$this->customer$path", $method === 'get' ? [] : ['name' => 'x'])->assertForbidden();
    }
    $dispatcher = SignedIn::as($this, $this->a, 'dispatcher');
    $dispatcher->post("/api/v1/customers/$this->customer/contacts", ['name' => 'Beto', 'email' => 'beto@example.test'])->assertCreated();
    $dispatcher->post("/api/v1/customers/$this->customer/addresses", ['label' => 'X', 'street' => 'Rua', 'city' => 'Cidade', 'state' => 'SP', 'postal_code' => '01310100'])->assertCreated();
    $dispatcher->post("/api/v1/customers/$this->customer/assets", ['asset_type' => 'Bomba'])->assertCreated();
});

test('AC-CUS-04-02 and BR-CUS-08: a change in a part is audited with the part, the action and the fields, never the values', function (): void {
    $contact = partContact($this, 'Ana Personal', ['phone' => '11977776666']);
    partAddress($this, ['street' => 'Rua Secreta 123']);
    $this->owner->patch("/api/v1/customers/$this->customer/contacts/{$contact['id']}", ['name' => 'Ana Nova']);
    $this->owner->delete("/api/v1/customers/$this->customer/contacts/{$contact['id']}");

    $events = $this->a->run(fn () => AuditLog::query()->where('entity_id', $this->customer)->where('event_type', 'customer.updated')->orderBy('occurred_at')->orderBy('id')->get());

    expect($events->map(fn ($event) => $event->changes['contacts']['action'] ?? $event->changes['addresses']['action'])->all())->toBe(['created', 'created', 'updated', 'removed'])
        ->and($events[0]->changes['contacts']['fields'])->toBe(['name', 'email', 'phone'])
        ->and(json_encode($events->pluck('changes')))->not->toContain('Ana')->not->toContain('Secreta')->not->toContain('11977776666')->not->toContain('example.test');
});
