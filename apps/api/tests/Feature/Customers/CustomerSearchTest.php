<?php

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Support\OpenApiContract;
use Tests\Support\ResetValkey;
use Tests\Support\SignedIn;
use Tests\Support\Tenants;

// US-CUS-08 (AC-CUS-08-01): the partial search of SCR-14 over name, trade name, e-mail and phone, with accents and case, and
// without wildcards of its own. The plan of the query under row level security is in CustomerSearchPlanTest.

uses(DatabaseTransactions::class);

beforeEach(function (): void {
    ResetValkey::sessionsAndLimits();
    $this->a = Tenants::create('Empresa A');
    $this->owner = SignedIn::as($this, $this->a, 'owner');
    foreach ([
        ['company', 'Condomínio Águas Claras', 'Águas', 'sindico@aguasclaras.test', '(11) 98888-7777'],
        ['individual', 'JOSÉ DA SILVA', null, 'jose@silva.test', null],
        ['company', 'São Paulo Serviços Ltda', 'SP Serviços', 'contato@spservicos.test', '11 3333-4444'],
        ['individual', 'Desconto 100% Ltda', null, 'desconto@example.test', null],
        ['individual', 'Ana_Maria', null, 'ana.maria@example.test', null],
        ['individual', 'Pedro Lima', null, null, '+1 415 555 0123'],
    ] as [$type, $name, $trade, $email, $phone]) {
        $this->owner->post('/api/v1/customers', array_filter(['type' => $type, 'name' => $name, 'trade_name' => $trade, 'email' => $email, 'phone' => $phone], fn ($v) => $v !== null))->assertCreated();
    }
});

function searchNames(object $test, string $term): array
{
    $response = $test->owner->get('/api/v1/customers?search='.rawurlencode($term));
    $response->assertOk();
    OpenApiContract::assertOperation($response, 'listCustomers');

    return $response->json('data.*.name');
}

test('the search matches a fragment of the name, in any case, with accents on both sides', function (): void {
    expect(searchNames($this, 'águas'))->toBe(['Condomínio Águas Claras'])
        ->and(searchNames($this, 'ÁGUAS'))->toBe(['Condomínio Águas Claras'])
        ->and(searchNames($this, 'condomínio'))->toBe(['Condomínio Águas Claras'])
        ->and(searchNames($this, 'CONDOMÍNIO ÁGUAS'))->toBe(['Condomínio Águas Claras'])
        ->and(searchNames($this, 'josé'))->toBe(['JOSÉ DA SILVA'])
        ->and(searchNames($this, 'José da'))->toBe(['JOSÉ DA SILVA'])
        ->and(searchNames($this, 'são paulo'))->toBe(['São Paulo Serviços Ltda'])
        ->and(searchNames($this, 'SERVIÇOS'))->toBe(['São Paulo Serviços Ltda'])
        ->and(searchNames($this, 'ltda'))->toBe(['Desconto 100% Ltda', 'São Paulo Serviços Ltda'])
        ->and(searchNames($this, 'ilva'))->toBe(['JOSÉ DA SILVA']);
});

test('the search reads the trade name, the e-mail and the phone, and a phone is found by the digits as it is typed', function (): void {
    expect(searchNames($this, 'sp serviços'))->toBe(['São Paulo Serviços Ltda'])
        ->and(searchNames($this, 'sindico@aguas'))->toBe(['Condomínio Águas Claras'])
        ->and(searchNames($this, 'SILVA.TEST'))->toBe(['JOSÉ DA SILVA'])
        ->and(searchNames($this, '98888-7777'))->toBe(['Condomínio Águas Claras'])
        ->and(searchNames($this, '(11) 98888'))->toBe(['Condomínio Águas Claras'])
        ->and(searchNames($this, '+55 11 98888'))->toBe(['Condomínio Águas Claras'])
        ->and(searchNames($this, '3333-4444'))->toBe(['São Paulo Serviços Ltda'])
        ->and(searchNames($this, '415 555'))->toBe(['Pedro Lima'])
        ->and(searchNames($this, '99999'))->toBe([]);
});

test('% and _ in the search are plain characters, not wildcards', function (): void {
    expect(searchNames($this, '100%'))->toBe(['Desconto 100% Ltda'])
        ->and(searchNames($this, 'a_m'))->toBe(['Ana_Maria'])
        ->and(searchNames($this, 'a%a'))->toBe([])
        ->and(searchNames($this, 'a\\'))->toBe([]);
});

test('the search does not ignore accents, so "jose da" does not find "JOSÉ DA SILVA" (unaccent is not adopted in the MVP)', function (): void {
    expect(searchNames($this, 'jose da'))->toBe([])
        ->and(searchNames($this, 'sao paulo'))->toBe([])
        ->and(searchNames($this, 'aguas cl'))->toBe([]);
});

test('the search combines with the type filter and the archive, and the total is of the filter', function (): void {
    $id = $this->owner->get('/api/v1/customers?search=jos%C3%A9')->json('data.0.id');

    expect($this->owner->get('/api/v1/customers?search=ltda&type=company')->json('data.*.name'))->toBe(['São Paulo Serviços Ltda'])
        ->and($this->owner->get('/api/v1/customers?search=ltda&per_page=1')->json('meta.total'))->toBe(2);

    $this->owner->post("/api/v1/customers/$id/archive")->assertNoContent();
    expect(searchNames($this, 'josé'))->toBe([])
        ->and($this->owner->get('/api/v1/customers?search=jos%C3%A9&include_archived=true')->json('data.*.name'))->toBe(['JOSÉ DA SILVA']);
});

test('a search never reaches another company', function (): void {
    $b = Tenants::create('Empresa B');
    SignedIn::as($this, $b, 'owner')->post('/api/v1/customers', ['type' => 'company', 'name' => 'Águas da B', 'email' => 'b@example.test'])->assertCreated();

    expect(searchNames($this, 'águas'))->toBe(['Condomínio Águas Claras'])
        ->and(searchNames($this, 'da b'))->toBe([]);
});
