<?php

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Customers\Models\Customer;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\OpenApiContract;
use Tests\Support\ResetValkey;
use Tests\Support\SignedIn;
use Tests\Support\Tenants;

// US-CUS-01 (AC-CUS-01-01..03), US-CUS-02 (AC-CUS-02-01..05), US-CUS-04 (AC-CUS-04-01, 02), US-CUS-08 (AC-CUS-08-01) and the base of
// US-SEC-03 and US-SEC-11 applied to customers: the registration, the validation of the document, the closed schema, the
// idempotent creation, the edit and its audit, the list and the isolation between companies.

uses(DatabaseTransactions::class);

const CUS_CPF = '529.982.247-25';
const CUS_CNPJ = '11.222.333/0001-81';

beforeEach(function (): void {
    ResetValkey::sessionsAndLimits();
    $this->a = Tenants::create('Empresa A');
    $this->b = Tenants::create('Empresa B');
    foreach (['administrator', 'dispatcher', 'technician'] as $role) {
        $this->a->addMember($role);
    }
});

/** @return array<string, mixed> */
function cusBody(array $override = []): array
{
    return [...['type' => 'company', 'name' => 'Condomínio Aurora', 'email' => 'Contato@Aurora.test'], ...$override];
}

/** A customer made through the API as the owner of the company; its id. */
function cusMake(object $test, object $tenant, array $override = []): string
{
    // One sign in per company and test: the login has its own rate limit
    $test->owners ??= [];
    $owner = $test->owners[$tenant->id()] ??= SignedIn::as($test, $tenant, 'owner');
    $response = $owner->post('/api/v1/customers', cusBody($override));
    $response->assertCreated();

    return (string) $response->json('data.id');
}

test('AC-CUS-01-01: a business is created in the company of the session, the e-mail is stored in lower case, and the response follows the contract', function (): void {
    $owner = SignedIn::as($this, $this->a, 'owner');

    $response = $owner->post('/api/v1/customers', cusBody(['trade_name' => 'Aurora', 'phone' => '(11) 98888-7777', 'internal_notes' => 'Acesso pela portaria B.']));

    $response->assertCreated()
        ->assertJsonPath('data.type', 'company')
        ->assertJsonPath('data.name', 'Condomínio Aurora')
        ->assertJsonPath('data.email', 'contato@aurora.test')
        ->assertJsonPath('data.phone', '5511988887777')
        ->assertJsonPath('data.has_document', false)
        ->assertJsonPath('data.document_masked', null)
        ->assertJsonPath('data.internal_notes', 'Acesso pela portaria B.')
        ->assertJsonPath('data.active_orders_count', 0)
        ->assertJsonPath('data.contacts', [])
        ->assertHeader('Location', '/api/v1/customers/'.$response->json('data.id'))
        ->assertHeaderMissing('Idempotency-Replayed');
    OpenApiContract::assertOperation($response, 'createCustomer');

    $this->a->run(function () use ($response): void {
        $row = Customer::query()->findOrFail($response->json('data.id'));
        expect((string) $row->company_id)->toBe($this->a->id())
            ->and((string) $row->created_by)->toBe((string) $this->a->owner->getKey());
    });
    $this->b->run(fn () => expect(Customer::query()->count())->toBe(0));
});

test('AC-CUS-01-02: invalid registrations are 422, a role without customers.create is 403, the others create', function (string $role, array $body, int $status, ?string $field): void {
    $browser = SignedIn::as($this, $this->a, $role);

    $response = $browser->post('/api/v1/customers', $body);

    $response->assertStatus($status);
    OpenApiContract::assertOperation($response, 'createCustomer', $status);
    if ($field !== null) {
        expect($response->json("errors.$field.0.code"))->not->toBeNull();
    }
})->with([
    'a person without a name' => ['dispatcher', ['type' => 'individual', 'email' => 'maria@example.test'], 422, 'name'],
    'a business without a company name' => ['dispatcher', ['type' => 'company', 'phone' => '11988887777'], 422, 'name'],
    'a person with a name and no e-mail and no phone' => ['dispatcher', ['type' => 'individual', 'name' => 'Maria Souza'], 422, 'email'],
    'an unknown type' => ['dispatcher', ['type' => 'government', 'name' => 'Prefeitura', 'email' => 'p@example.test'], 422, 'type'],
    'an e-mail that is not one' => ['dispatcher', ['type' => 'individual', 'name' => 'Maria', 'email' => 'maria'], 422, 'email'],
    'a trade name on a person' => ['dispatcher', ['type' => 'individual', 'name' => 'Maria', 'trade_name' => 'Mimi', 'email' => 'maria@example.test'], 422, 'trade_name'],
    'a technician' => ['technician', ['type' => 'individual', 'name' => 'Maria Souza', 'email' => 'maria@example.test'], 403, null],
    'a dispatcher with a valid person' => ['dispatcher', ['type' => 'individual', 'name' => 'Maria Souza', 'email' => 'maria@example.test'], 201, null],
    'an administrator with a valid business' => ['administrator', ['type' => 'company', 'name' => 'Aurora', 'phone' => '11988887777'], 201, null],
]);

test('AC-CUS-01-03: the phone is stored as digits with the country code, a phone that is not one is a 422', function (): void {
    $owner = SignedIn::as($this, $this->a, 'owner');

    expect($owner->post('/api/v1/customers', cusBody(['phone' => '(11) 99999-0000']))->json('data.phone'))->toBe('5511999990000')
        ->and($owner->post('/api/v1/customers', cusBody(['phone' => '+1 (415) 555-0123']))->json('data.phone'))->toBe('14155550123');
    $owner->post('/api/v1/customers', cusBody(['phone' => 'ligue para mim']))->assertStatus(422)->assertJsonPath('errors.phone.0.code', 'invalid_format');
    $owner->post('/api/v1/customers', cusBody(['email' => null, 'phone' => '123']))->assertStatus(422);
});

test('AC-CUS-02-01: the check digits of the document and its type of person', function (string $type, string $document, int $status, ?string $code): void {
    $owner = SignedIn::as($this, $this->a, 'owner');

    $response = $owner->post('/api/v1/customers', cusBody(['type' => $type, 'document' => $document]));

    $response->assertStatus($status);
    OpenApiContract::assertOperation($response, 'createCustomer', $status);
    if ($code !== null) {
        $response->assertJsonPath('errors.document.0.code', $code);
    }
    // AC-CUS-02-05: neither the message nor the body repeats the number
    expect($response->getContent())->not->toContain($document)->not->toContain(preg_replace('/\D/', '', $document) ?: 'x');
})->with([
    'a valid CPF' => ['individual', '529.982.247-25', 201, null],
    'a repeated sequence' => ['individual', '111.111.111-11', 422, 'document_invalid'],
    'a wrong check digit' => ['individual', '529.982.247-26', 422, 'document_invalid'],
    'a wrong size' => ['individual', '12345', 422, 'document_invalid'],
    'a CNPJ on a person' => ['individual', '11.222.333/0001-81', 422, 'document_type_mismatch'],
    'a valid CNPJ' => ['company', '11.222.333/0001-81', 201, null],
    'a CNPJ with a wrong check digit' => ['company', '11.222.333/0001-82', 422, 'document_invalid'],
    'a CPF on a business' => ['company', '529.982.247-25', 422, 'document_type_mismatch'],
]);

test('AC-CUS-02-02: the alphanumeric CNPJ of the Receita Federal is accepted, with the mask and without', function (): void {
    $owner = SignedIn::as($this, $this->a, 'owner');

    $first = $owner->post('/api/v1/customers', cusBody(['document' => '12.ABC.345/01DE-35']));
    $first->assertCreated()->assertJsonPath('data.document_masked', '**.***.345/01DE-**')->assertJsonPath('data.has_document', true);
    OpenApiContract::assertOperation($first, 'createCustomer');

    $owner->post('/api/v1/customers', cusBody(['document' => '12ABC34501DE36']))->assertStatus(422)->assertJsonPath('errors.document.0.code', 'document_invalid');
});

test('AC-CUS-02-03 and ISO-28: the document is stored encrypted with a blind hash of company and document, and the same document in B has another hash', function (): void {
    $idA = cusMake($this, $this->a, ['type' => 'individual', 'name' => 'Maria Souza', 'document' => CUS_CPF]);
    $idB = cusMake($this, $this->b, ['type' => 'individual', 'name' => 'Maria Souza', 'document' => CUS_CPF]);

    $rowA = $this->a->run(fn () => DB::selectOne('select document_encrypted, document_hash, document_hash_version, search_text from customers where id = ?', [$idA]));
    $rowB = $this->b->run(fn () => DB::selectOne('select document_hash from customers where id = ?', [$idB]));
    $key = (string) base64_decode(substr((string) config('serviceflow.documents.hash_key'), 7), true);

    expect($rowA->document_encrypted)->not->toContain('52998224725')->not->toContain('529.982.247-25')
        ->and(Crypt::decryptString($rowA->document_encrypted))->toBe('52998224725')
        ->and($rowA->document_hash)->toBe(hash_hmac('sha256', $this->a->id().':52998224725', $key))
        ->and($rowB->document_hash)->toBe(hash_hmac('sha256', $this->b->id().':52998224725', $key))
        ->and($rowA->document_hash)->not->toBe($rowB->document_hash)
        ->and($rowA->document_hash_version)->toBe(1)
        ->and($rowA->search_text)->not->toContain('52998224725');
});

test('AC-CUS-02-04: a document is unique in the company, archived customers included, and free in another company', function (): void {
    $owner = SignedIn::as($this, $this->a, 'owner');
    $first = cusMake($this, $this->a, ['type' => 'individual', 'name' => 'Maria Souza', 'document' => CUS_CPF]);

    $duplicate = $owner->post('/api/v1/customers', cusBody(['type' => 'individual', 'name' => 'Outra Maria', 'document' => '52998224725']));
    $duplicate->assertStatus(409)->assertJsonPath('code', 'customer_document_duplicate')->assertJsonPath('existing_customer_id', $first)->assertJsonPath('existing_archived', false);
    OpenApiContract::assertOperation($duplicate, 'createCustomer', 409);

    $owner->post("/api/v1/customers/$first/archive")->assertNoContent();
    $archived = $owner->post('/api/v1/customers', cusBody(['type' => 'individual', 'name' => 'Outra Maria', 'document' => CUS_CPF]));
    $archived->assertStatus(409)->assertJsonPath('existing_customer_id', $first)->assertJsonPath('existing_archived', true);
    expect($archived->getContent())->not->toContain('52998224725')->not->toContain(CUS_CPF);

    SignedIn::as($this, $this->b, 'owner')->post('/api/v1/customers', cusBody(['type' => 'individual', 'name' => 'Maria Souza', 'document' => CUS_CPF]))->assertCreated();
});

test('US-SEC-03 and US-SEC-11: the schema is closed, so a forged company_id, an id, an author or a column of the table is a 422 field_not_allowed', function (): void {
    $owner = SignedIn::as($this, $this->a, 'owner');

    foreach (['company_id' => $this->b->id(), 'id' => (string) Str::uuid7(), 'created_by' => (string) $this->b->owner->getKey(), 'deleted_at' => '2026-01-01T00:00:00Z',
        'document_hash' => str_repeat('a', 64), 'document_encrypted' => 'x', 'search_text' => 'x', 'archived_at' => null, 'active_orders_count' => 9] as $field => $value) {
        $response = $owner->post('/api/v1/customers', cusBody([$field => $value]));

        $response->assertStatus(422)->assertJsonPath("errors.$field.0.code", 'field_not_allowed');
        OpenApiContract::assertOperation($response, 'createCustomer', 422);
    }
    $this->a->run(fn () => expect(Customer::withTrashed()->count())->toBe(0));

    $id = cusMake($this, $this->a);
    $owner->patch("/api/v1/customers/$id", ['company_id' => $this->b->id()])->assertStatus(422)->assertJsonPath('errors.company_id.0.code', 'field_not_allowed');
    $owner->patch("/api/v1/customers/$id", ['type' => 'individual'])->assertStatus(422)->assertJsonPath('errors.type.0.code', 'field_not_allowed');
});

test('the same Idempotency-Key repeats the first response, another body with the key is a 422, no key makes two customers', function (): void {
    $owner = SignedIn::as($this, $this->a, 'owner');
    $body = cusBody(['type' => 'individual', 'name' => 'Maria Souza', 'document' => CUS_CPF]);

    $first = $owner->post('/api/v1/customers', $body, ['Idempotency-Key' => 'key-0001']);
    $second = $owner->post('/api/v1/customers', $body, ['Idempotency-Key' => 'key-0001']);

    $first->assertCreated()->assertHeaderMissing('Idempotency-Replayed');
    $second->assertCreated()->assertHeader('Idempotency-Replayed', 'true')->assertHeader('Location', '/api/v1/customers/'.$first->json('data.id'));
    expect($second->json('data'))->toEqual($first->json('data'));
    OpenApiContract::assertOperation($second, 'createCustomer');
    $this->a->run(fn () => expect(Customer::query()->count())->toBe(1));

    $owner->post('/api/v1/customers', cusBody(['name' => 'Outro nome']), ['Idempotency-Key' => 'key-0001'])->assertStatus(422)->assertJsonPath('code', 'idempotency_key_reuse');
    $owner->post('/api/v1/customers', cusBody(['type' => 'individual', 'name' => 'Maria Souza', 'document' => '529.982.247-26']), ['Idempotency-Key' => 'key-0001'])->assertStatus(422);

    $owner->post('/api/v1/customers', cusBody(), ['Idempotency-Key' => 'key-0002'])->assertCreated();
    $owner->post('/api/v1/customers', cusBody())->assertCreated();
    $owner->post('/api/v1/customers', cusBody())->assertCreated();
    $this->a->run(fn () => expect(Customer::query()->count())->toBe(4));

    // the key row holds neither the document nor its digits
    $stored = $this->a->run(fn () => DB::selectOne('select count(*) c from idempotency_keys where route = ? and (request_hash::text like ? or response_body::text like ?)', ['createCustomer', '%52998224725%', '%52998224725%']));
    expect($stored->c)->toBe(0);
    // the same key of the other company is another key
    SignedIn::as($this, $this->b, 'owner')->post('/api/v1/customers', $body, ['Idempotency-Key' => 'key-0001'])->assertCreated()->assertHeaderMissing('Idempotency-Replayed');
    $owner->post('/api/v1/customers', cusBody(), ['Idempotency-Key' => str_repeat('k', 300)])->assertStatus(422);
});

test('a failed idempotent creation leaves nothing: the key is free again after a document conflict', function (): void {
    $owner = SignedIn::as($this, $this->a, 'owner');
    cusMake($this, $this->a, ['type' => 'individual', 'name' => 'Maria', 'document' => CUS_CPF]);
    $body = cusBody(['type' => 'individual', 'name' => 'Outra', 'document' => CUS_CPF]);

    $owner->post('/api/v1/customers', $body, ['Idempotency-Key' => 'key-9'])->assertStatus(409);
    $this->a->run(fn () => expect(DB::selectOne('select count(*) c from idempotency_keys where key = ?', ['key-9'])->c)->toBe(0));
    $owner->post('/api/v1/customers', cusBody(['name' => 'Sem documento']), ['Idempotency-Key' => 'key-9'])->assertCreated();
});

test('US-CUS-04: the edit changes only what was sent, keeps the type, and answers with the detail; an empty body is a 422', function (): void {
    $owner = SignedIn::as($this, $this->a, 'owner');
    $id = cusMake($this, $this->a, ['trade_name' => 'Aurora', 'phone' => '11988887777']);

    $response = $owner->patch("/api/v1/customers/$id", ['phone' => '(11) 95555-4444', 'internal_notes' => 'Falar com o zelador.', 'trade_name' => null]);

    $response->assertOk()->assertJsonPath('data.phone', '5511955554444')->assertJsonPath('data.internal_notes', 'Falar com o zelador.')
        ->assertJsonPath('data.trade_name', null)->assertJsonPath('data.name', 'Condomínio Aurora')->assertJsonPath('data.email', 'contato@aurora.test');
    OpenApiContract::assertOperation($response, 'updateCustomer');

    $empty = $owner->patch("/api/v1/customers/$id", []);
    $empty->assertStatus(422);
    OpenApiContract::assertOperation($empty, 'updateCustomer', 422);
    $owner->patch("/api/v1/customers/$id", ['email' => null, 'phone' => null])->assertStatus(422)->assertJsonPath('errors.email.0.code', 'contact_required');
    $owner->patch("/api/v1/customers/$id", ['email' => null])->assertOk()->assertJsonPath('data.email', null)->assertJsonPath('data.phone', '5511955554444');
});

test('AC-CUS-04-02 and AC-CUS-03-02: an edit is audited with the field that changed and never its value; a document edit says only changed', function (): void {
    $owner = SignedIn::as($this, $this->a, 'owner');
    $id = cusMake($this, $this->a, ['type' => 'individual', 'name' => 'Maria Souza', 'phone' => '11988887777']);

    $owner->patch("/api/v1/customers/$id", ['phone' => '11955554444', 'document' => CUS_CPF, 'name' => 'Maria S. Souza', 'internal_notes' => 'Portaria exige agendamento'])->assertOk();
    $owner->patch("/api/v1/customers/$id", ['phone' => '11955554444'])->assertOk();

    $events = $this->a->run(fn () => AuditLog::query()->where('entity_id', $id)->orderBy('occurred_at')->orderBy('id')->get());
    $update = $events->firstWhere('event_type', 'customer.updated');

    expect($events->pluck('event_type')->all())->toBe(['customer.created', 'customer.updated'])
        ->and($update->actor_user_id)->toBe((string) $this->a->owner->getKey())
        ->and($update->changes)->toEqual(['name' => ['changed' => true], 'document' => ['changed' => true], 'phone' => ['changed' => true], 'internal_notes' => ['changed' => true]])
        ->and(json_encode($events->map->only(['changes', 'restricted_changes', 'reason'])))->not->toContain('52998224725')->not->toContain('Maria S.')->not->toContain('11955554444')->not->toContain('Portaria');
});

test('a document can be changed to a free one, kept, removed with null, and cannot be taken from another customer', function (): void {
    $owner = SignedIn::as($this, $this->a, 'owner');
    $id = cusMake($this, $this->a, ['type' => 'individual', 'name' => 'Maria', 'document' => CUS_CPF]);
    $other = cusMake($this, $this->a, ['type' => 'individual', 'name' => 'João', 'document' => '123.456.789-09']);

    $owner->patch("/api/v1/customers/$id", ['document' => '529.982.247-25'])->assertOk()->assertJsonPath('data.document_masked', '***.***.247-**');
    $same = $this->a->run(fn () => AuditLog::query()->where('entity_id', $id)->where('event_type', 'customer.updated')->count());
    expect($same)->toBe(0);

    $duplicate = $owner->patch("/api/v1/customers/$id", ['document' => '123.456.789-09']);
    $duplicate->assertStatus(409)->assertJsonPath('existing_customer_id', $other);
    OpenApiContract::assertOperation($duplicate, 'updateCustomer', 409);
    $owner->patch("/api/v1/customers/$id", ['document' => '11.222.333/0001-81'])->assertStatus(422)->assertJsonPath('errors.document.0.code', 'document_type_mismatch');
    $owner->patch("/api/v1/customers/$id", ['document' => '123'])->assertStatus(422)->assertJsonPath('errors.document.0.code', 'document_invalid');

    $owner->patch("/api/v1/customers/$id", ['document' => null])->assertOk()->assertJsonPath('data.has_document', false)->assertJsonPath('data.document_masked', null);
    $this->a->run(fn () => expect(Customer::query()->find($id)->document_hash)->toBeNull());
    $owner->patch("/api/v1/customers/$other", ['document' => CUS_CPF])->assertOk();
});

test('AC-CUS-04-01 and BR-CUS-14: the internal notes are read by who may view customers; the technician cannot reach the customer at all', function (): void {
    $id = cusMake($this, $this->a, ['name' => 'Condomínio Aurora', 'internal_notes' => 'Portaria exige agendamento']);

    foreach (['owner', 'administrator', 'dispatcher'] as $role) {
        SignedIn::as($this, $this->a, $role)->get("/api/v1/customers/$id")->assertOk()->assertJsonPath('data.internal_notes', 'Portaria exige agendamento');
    }
    $technician = SignedIn::as($this, $this->a, 'technician');
    $technician->get("/api/v1/customers/$id")->assertForbidden();
    expect($technician->get('/api/v1/customers')->assertForbidden()->getContent())->not->toContain('Portaria');
});

test('AC-CUS-08-01: the list is paginated, filtered, sorted, shows the city of the primary address, and carries no document', function (): void {
    $owner = SignedIn::as($this, $this->a, 'owner');
    foreach (range(1, 27) as $n) {
        $id = cusMake($this, $this->a, ['name' => sprintf('Cliente %02d', $n), 'type' => $n % 2 === 0 ? 'individual' : 'company', 'document' => $n === 1 ? CUS_CNPJ : null]);
        if ($n === 3) {
            $owner->post("/api/v1/customers/$id/addresses", ['label' => 'Sede', 'street' => 'Rua A', 'city' => 'Campinas', 'state' => 'SP', 'postal_code' => '13000-000', 'is_primary' => true])->assertCreated();
        }
    }
    cusMake($this, $this->b, ['name' => 'Cliente da B']);

    $page1 = $owner->get('/api/v1/customers');
    $page1->assertOk()->assertJsonPath('meta.total', 27)->assertJsonPath('meta.per_page', 25)->assertJsonPath('meta.last_page', 2)->assertJsonPath('data.0.name', 'Cliente 01');
    OpenApiContract::assertOperation($page1, 'listCustomers');
    expect($page1->json('data'))->toHaveCount(25)
        ->and(array_keys($page1->json('data.0')))->toBe(['id', 'type', 'name', 'trade_name', 'email', 'phone', 'primary_city', 'primary_state', 'active_orders_count', 'archived_at'])
        ->and($page1->getContent())->not->toContain('document')->not->toContain('internal_notes')->not->toContain('Cliente da B')
        ->and(collect($page1->json('data'))->firstWhere('name', 'Cliente 03'))->toMatchArray(['primary_city' => 'Campinas', 'primary_state' => 'SP']);

    expect($owner->get('/api/v1/customers?page=2')->json('data'))->toHaveCount(2)
        ->and($owner->get('/api/v1/customers?type=individual&per_page=100')->json('meta.total'))->toBe(13)
        ->and($owner->get('/api/v1/customers?sort=-name&per_page=2')->json('data.0.name'))->toBe('Cliente 27')
        ->and($owner->get('/api/v1/customers?search=cliente 05')->json('data.0.name'))->toBe('Cliente 05')
        ->and($owner->get('/api/v1/customers?search=cliente&type=company&per_page=5')->json('links.next'))->toContain('search=cliente')->toContain('type=company');

    $owner->get('/api/v1/customers?sort=document')->assertStatus(422);
    $owner->get('/api/v1/customers?per_page=101')->assertStatus(422);
    $owner->get('/api/v1/customers?search=a')->assertStatus(422)->assertJsonPath('errors.search.0.code', 'too_short');
    OpenApiContract::assertOperation($owner->get('/api/v1/customers?type=alien'), 'listCustomers', 422);
});

test('the list does not run a query per row (NFR-PERF-05)', function (): void {
    $owner = SignedIn::as($this, $this->a, 'owner');
    foreach (range(1, 3) as $n) {
        cusMake($this, $this->a, ['name' => "Cliente $n"]);
    }
    $owner->get('/api/v1/customers');
    DB::enableQueryLog();
    $owner->get('/api/v1/customers');
    $few = count(DB::getQueryLog());

    foreach (range(4, 20) as $n) {
        cusMake($this, $this->a, ['name' => "Cliente $n"]);
    }
    DB::flushQueryLog();
    $owner->get('/api/v1/customers');
    $many = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($many)->toBe($few);
});

test('the detail of a customer carries its contacts, addresses and equipment; an archived one is still readable', function (): void {
    $owner = SignedIn::as($this, $this->a, 'owner');
    $id = cusMake($this, $this->a, ['document' => CUS_CNPJ]);
    $owner->post("/api/v1/customers/$id/contacts", ['name' => 'Helena', 'email' => 'helena@example.test'])->assertCreated();
    $owner->post("/api/v1/customers/$id/addresses", ['label' => 'Sede', 'street' => 'Rua A', 'city' => 'Campinas', 'state' => 'SP', 'postal_code' => '13000000', 'is_primary' => true])->assertCreated();
    $owner->post("/api/v1/customers/$id/assets", ['asset_type' => 'Split', 'serial_number' => 'SN-1'])->assertCreated();

    $detail = $owner->get("/api/v1/customers/$id");

    $detail->assertOk()->assertJsonPath('data.document_masked', '**.***.333/0001-**')->assertJsonPath('data.primary_city', 'Campinas')
        ->assertJsonCount(1, 'data.contacts')->assertJsonCount(1, 'data.addresses')->assertJsonCount(1, 'data.assets');
    OpenApiContract::assertOperation($detail, 'getCustomer');

    $owner->post("/api/v1/customers/$id/archive")->assertNoContent();
    $archived = $owner->get("/api/v1/customers/$id");
    $archived->assertOk();
    expect($archived->json('data.archived_at'))->not->toBeNull();
    OpenApiContract::assertOperation($archived, 'getCustomer');
});

test('US-SEC-03: the customer of B is a 404 for A on the three reads and the edit, like an id that does not exist, and a role without permission is 403 first', function (): void {
    $ofB = cusMake($this, $this->b, ['name' => 'Cliente da B']);
    $owner = SignedIn::as($this, $this->a, 'owner');

    foreach ([$ofB, (string) Str::uuid7(), 'not-a-uuid'] as $id) {
        $owner->get("/api/v1/customers/$id")->assertNotFound()->assertJsonPath('code', 'not_found');
        OpenApiContract::assertOperation($owner->get("/api/v1/customers/$id"), 'getCustomer', 404);
        $notFound = $owner->patch("/api/v1/customers/$id", ['phone' => '11988887777']);
        $notFound->assertNotFound();
        OpenApiContract::assertOperation($notFound, 'updateCustomer', 404);
    }
    SignedIn::as($this, $this->a, 'technician')->get("/api/v1/customers/$ofB")->assertForbidden();
    $this->b->run(fn () => expect(Customer::query()->find($ofB)->phone)->toBeNull());
});

test('the list of A never shows B, even on a search for a name that exists only in B', function (): void {
    cusMake($this, $this->b, ['name' => 'Cliente Exclusivo da B', 'email' => 'exclusivo@b.test']);
    $owner = SignedIn::as($this, $this->a, 'owner');

    expect($owner->get('/api/v1/customers?search=exclusivo')->json('data'))->toBe([])
        ->and($owner->get('/api/v1/customers?search=exclusivo&include_archived=true')->json('data'))->toBe([])
        ->and($owner->get('/api/v1/customers')->json('meta.total'))->toBe(0);
});

test('US-CUS-09 (BR-CUS-12): archiving is allowed to the roles with customers.delete, hides the customer from the list, and a second archive is a 409', function (): void {
    $id = cusMake($this, $this->a, ['name' => 'Maria Souza', 'type' => 'individual']);
    $owner = SignedIn::as($this, $this->a, 'owner');

    foreach (['dispatcher', 'technician'] as $role) {
        $denied = SignedIn::as($this, $this->a, $role)->post("/api/v1/customers/$id/archive");
        $denied->assertForbidden();
        OpenApiContract::assertOperation($denied, 'archiveCustomer', 403);
    }

    $archived = SignedIn::as($this, $this->a, 'administrator')->post("/api/v1/customers/$id/archive");
    $archived->assertNoContent();
    OpenApiContract::assertOperation($archived, 'archiveCustomer');

    expect($owner->get('/api/v1/customers')->json('data'))->toBe([])
        ->and($owner->get('/api/v1/customers?include_archived=true')->json('data.0.archived_at'))->not->toBeNull();
    $again = $owner->post("/api/v1/customers/$id/archive");
    $again->assertStatus(409)->assertJsonPath('code', 'customer_already_archived');
    OpenApiContract::assertOperation($again, 'archiveCustomer', 409);

    $event = $this->a->run(fn () => AuditLog::query()->where('entity_id', $id)->where('event_type', 'customer.archived')->get());
    expect($event)->toHaveCount(1)->and($event[0]->changes)->toBeNull();
    // BR-CUS-13: the application has no DELETE on the table, so a physical delete cannot happen from here
    expect(fn () => $this->a->run(fn () => DB::delete('delete from customers where id = ?', [$id])))->toThrow(QueryException::class);
});

test('an archived customer cannot be edited: 409 customer_archived on the edit and on every part', function (): void {
    $owner = SignedIn::as($this, $this->a, 'owner');
    $id = cusMake($this, $this->a);
    $contact = $owner->post("/api/v1/customers/$id/contacts", ['name' => 'Helena', 'email' => 'h@example.test'])->json('data.id');
    $owner->post("/api/v1/customers/$id/archive")->assertNoContent();

    foreach ([
        ['patch', "/api/v1/customers/$id", ['phone' => '11988887777'], 'updateCustomer'],
        ['post', "/api/v1/customers/$id/contacts", ['name' => 'Beto', 'email' => 'b@example.test'], 'createCustomerContact'],
        ['patch', "/api/v1/customers/$id/contacts/$contact", ['name' => 'Helena P.'], 'updateCustomerContact'],
        ['delete', "/api/v1/customers/$id/contacts/$contact", [], 'deleteCustomerContact'],
        ['post', "/api/v1/customers/$id/addresses", ['label' => 'Sede', 'street' => 'Rua', 'city' => 'Campinas', 'state' => 'SP', 'postal_code' => '13000000'], 'createCustomerAddress'],
        ['post', "/api/v1/customers/$id/assets", ['asset_type' => 'Split'], 'createCustomerAsset'],
    ] as [$method, $path, $body, $operation]) {
        $response = $owner->{$method}($path, $body);
        $response->assertStatus(409)->assertJsonPath('code', 'customer_archived');
        OpenApiContract::assertOperation($response, $operation, 409);
    }
});
