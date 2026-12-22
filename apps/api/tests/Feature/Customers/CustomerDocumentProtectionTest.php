<?php

use App\Modules\Audit\Models\AuditLog;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\OpenApiContract;
use Tests\Support\ResetValkey;
use Tests\Support\SignedIn;
use Tests\Support\Tenants;

// US-CUS-03 (AC-CUS-03-01, 02), US-CUS-02 (AC-CUS-02-03, 05), US-CUS-08 (AC-CUS-08-02) and US-SEC-12 (AC-SEC-12-01) for the CPF and the
// CNPJ: the mask by default, the reveal only for customers.view_sensitive and with no audit event in the MVP, the exact search
// by blind hash with the document in the body, and the proof that the number appears in no response, log, audit row or key row.

uses(DatabaseTransactions::class);

const DOC_CPF = '529.982.247-25';
const DOC_CPF_DIGITS = '52998224725';

beforeEach(function (): void {
    ResetValkey::sessionsAndLimits();
    $this->stream = tempnam(sys_get_temp_dir(), 'sf-doc-log-');
    config(['logging.default' => 'json', 'logging.channels.json.handler_with.stream' => $this->stream]);
    $this->a = Tenants::create('Empresa A');
    $this->b = Tenants::create('Empresa B');
    foreach (['administrator', 'dispatcher', 'technician'] as $role) {
        $this->a->addMember($role);
    }
    $this->owner = SignedIn::as($this, $this->a, 'owner');
    $this->person = $this->owner->post('/api/v1/customers', ['type' => 'individual', 'name' => 'Maria Souza', 'phone' => '11988887777', 'document' => DOC_CPF])->json('data.id');
});

afterEach(function (): void {
    @unlink($this->stream);
});

test('AC-CUS-03-01: the detail shows only the mask to every role that reads it, and the technician reads nothing', function (string $role, int $status): void {
    $response = SignedIn::as($this, $this->a, $role)->get("/api/v1/customers/$this->person");

    $response->assertStatus($status);
    if ($status === 200) {
        $response->assertJsonPath('data.document_masked', '***.982.247-**')->assertJsonPath('data.has_document', true);
        expect($response->getContent())->not->toContain(DOC_CPF_DIGITS)->not->toContain(DOC_CPF)->not->toContain('document_hash');
    }
    OpenApiContract::assertOperation($response, 'getCustomer', $status);
})->with([['owner', 200], ['administrator', 200], ['dispatcher', 200], ['technician', 403]]);

test('AC-CUS-03-01 and BR-PER-12: the reveal gives the document in the clear to customers.view_sensitive, with no cache and no audit event in the MVP', function (): void {
    $events = fn (): int => $this->a->run(fn () => AuditLog::query()->count());
    $before = $events();

    foreach (['owner', 'administrator'] as $role) {
        $response = SignedIn::as($this, $this->a, $role)->post("/api/v1/customers/$this->person/document/reveal");

        $response->assertOk()->assertJsonPath('data.document', DOC_CPF_DIGITS)->assertJsonPath('data.document_formatted', DOC_CPF);
        expect($response->headers->get('Cache-Control'))->toContain('no-store');
        OpenApiContract::assertOperation($response, 'revealCustomerDocument');
    }
    foreach (['dispatcher', 'technician'] as $role) {
        $denied = SignedIn::as($this, $this->a, $role)->post("/api/v1/customers/$this->person/document/reveal");
        $denied->assertForbidden();
        OpenApiContract::assertOperation($denied, 'revealCustomerDocument', 403);
        expect($denied->getContent())->not->toContain(DOC_CPF_DIGITS);
    }

    expect($events())->toBe($before);
});

test('the reveal of an alphanumeric CNPJ, of a customer without a document, and of a customer of B', function (): void {
    $company = $this->owner->post('/api/v1/customers', ['type' => 'company', 'name' => 'Aurora', 'email' => 'a@example.test', 'document' => '12.ABC.345/01DE-35'])->json('data.id');
    $none = $this->owner->post('/api/v1/customers', ['type' => 'company', 'name' => 'Sem documento', 'email' => 's@example.test'])->json('data.id');
    $ofB = SignedIn::as($this, $this->b, 'owner')->post('/api/v1/customers', ['type' => 'individual', 'name' => 'Da B', 'email' => 'b@example.test', 'document' => '123.456.789-09'])->json('data.id');

    $this->owner->post("/api/v1/customers/$company/document/reveal")->assertOk()->assertJsonPath('data.document', '12ABC34501DE35')->assertJsonPath('data.document_formatted', '12.ABC.345/01DE-35');

    $missing = $this->owner->post("/api/v1/customers/$none/document/reveal");
    $missing->assertNotFound()->assertJsonPath('code', 'document_not_found');
    OpenApiContract::assertOperation($missing, 'revealCustomerDocument', 404);

    foreach ([$ofB, (string) Str::uuid7(), 'not-a-uuid'] as $id) {
        $notFound = $this->owner->post("/api/v1/customers/$id/document/reveal");
        $notFound->assertNotFound()->assertJsonPath('code', 'not_found');
        expect($notFound->getContent())->not->toContain('12345678909');
    }
});

test('AC-CUS-08-02: the exact search finds the customer by the document in the body, archived ones included, in any writing of the number', function (): void {
    $found = $this->owner->post('/api/v1/customers/search', ['document' => DOC_CPF]);

    $found->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $this->person)->assertJsonPath('data.0.name', 'Maria Souza');
    expect($found->headers->get('Cache-Control'))->toContain('no-store')
        ->and($found->getContent())->not->toContain(DOC_CPF_DIGITS)->not->toContain('document');
    OpenApiContract::assertOperation($found, 'searchCustomersByDocument');

    expect($this->owner->post('/api/v1/customers/search', ['document' => DOC_CPF_DIGITS])->json('data.0.id'))->toBe($this->person)
        ->and($this->owner->post('/api/v1/customers/search', ['document' => '529.982.247-25'])->json('data.0.id'))->toBe($this->person)
        ->and($this->owner->post('/api/v1/customers/search', ['document' => '123.456.789-09'])->json('data'))->toBe([]);

    $this->owner->post("/api/v1/customers/$this->person/archive")->assertNoContent();
    $archived = $this->owner->post('/api/v1/customers/search', ['document' => DOC_CPF]);
    expect($archived->json('data.0.id'))->toBe($this->person)->and($archived->json('data.0.archived_at'))->not->toBeNull();
});

test('the search by document is exact, per company, validated, and the document is in no URL', function (): void {
    SignedIn::as($this, $this->b, 'owner')->post('/api/v1/customers', ['type' => 'individual', 'name' => 'Maria da B', 'email' => 'b@example.test', 'document' => DOC_CPF])->assertCreated();

    // B has the same document, but A finds only its own customer, and the other way round
    expect($this->owner->post('/api/v1/customers/search', ['document' => DOC_CPF])->json('data.*.name'))->toBe(['Maria Souza'])
        ->and(SignedIn::as($this, $this->b, 'owner')->post('/api/v1/customers/search', ['document' => DOC_CPF])->json('data.*.name'))->toBe(['Maria da B']);

    foreach (['111.111.111-11', '529.982.247-26', '12345', 'abc'] as $invalid) {
        $response = $this->owner->post('/api/v1/customers/search', ['document' => $invalid]);
        $response->assertStatus(422)->assertJsonPath('errors.document.0.code', 'document_invalid');
        OpenApiContract::assertOperation($response, 'searchCustomersByDocument', 422);
        expect($response->getContent())->not->toContain($invalid);
    }
    // the contract allows digits, letters and the characters of the mask only
    $this->owner->post('/api/v1/customers/search', ['document' => '529 982 247 25'])->assertStatus(422)->assertJsonPath('errors.document.0.code', 'invalid_format');
    $this->owner->post('/api/v1/customers/search', [])->assertStatus(422)->assertJsonPath('errors.document.0.code', 'required');
    $this->owner->post('/api/v1/customers/search', ['document' => DOC_CPF, 'name' => 'Maria'])->assertStatus(422)->assertJsonPath('errors.name.0.code', 'field_not_allowed');
    // a document on the query of the list is not a filter: the list is not narrowed by it (it is what the log redaction is for)
    expect($this->owner->get('/api/v1/customers?document='.DOC_CPF_DIGITS)->json('meta.total'))->toBe(1);

    foreach (['dispatcher' => 200, 'technician' => 403] as $role => $status) {
        $response = SignedIn::as($this, $this->a, $role)->post('/api/v1/customers/search', ['document' => DOC_CPF]);
        $response->assertStatus($status);
        OpenApiContract::assertOperation($response, 'searchCustomersByDocument', $status);
    }
});

test('US-SEC-12 (AC-SEC-12-01): the number is in no response of the API, no log line, no audit row, no idempotency key and no failed job', function (): void {
    $other = '123.456.789-09';
    $numbers = [DOC_CPF, DOC_CPF_DIGITS, $other, '12345678909'];
    $bodies = [];
    $record = function ($response) use (&$bodies): void {
        $bodies[] = $response->getContent();
    };

    $record($this->owner->post('/api/v1/customers', ['type' => 'individual', 'name' => 'João', 'email' => 'j@example.test', 'document' => $other], ['Idempotency-Key' => 'leak-1']));
    $record($this->owner->post('/api/v1/customers', ['type' => 'individual', 'name' => 'João', 'email' => 'j@example.test', 'document' => $other], ['Idempotency-Key' => 'leak-1']));
    $record($this->owner->post('/api/v1/customers', ['type' => 'individual', 'name' => 'Outro', 'email' => 'o@example.test', 'document' => $other]));
    $record($this->owner->post('/api/v1/customers', ['type' => 'individual', 'name' => 'Outro', 'email' => 'o@example.test', 'document' => '123.456.789-10']));
    $record($this->owner->post('/api/v1/customers', ['type' => 'company', 'name' => 'Outro', 'email' => 'o@example.test', 'document' => DOC_CPF]));
    $record($this->owner->patch("/api/v1/customers/$this->person", ['document' => '987.654.321-00']));
    $record($this->owner->patch("/api/v1/customers/$this->person", ['document' => DOC_CPF, 'phone' => '11977776666']));
    $record($this->owner->get('/api/v1/customers?per_page=100'));
    $record($this->owner->get('/api/v1/customers?include_archived=true&search=maria'));
    $record($this->owner->get("/api/v1/customers/$this->person"));
    $record($this->owner->post('/api/v1/customers/search', ['document' => $other]));
    $record($this->owner->post('/api/v1/customers/search', ['document' => '000.000.000-00']));
    $record($this->owner->post("/api/v1/customers/$this->person/archive"));
    $record(SignedIn::as($this, $this->a, 'dispatcher')->post("/api/v1/customers/$this->person/document/reveal"));

    // AC-SEC-12-01: an internal error while the number is in the body. The key of the hash is missing, so the creation fails with a 500.
    config(['serviceflow.documents.hash_key' => null]);
    $failure = $this->owner->post('/api/v1/customers', ['type' => 'individual', 'name' => 'Falha', 'email' => 'f@example.test', 'document' => '111.444.777-35']);
    config(['serviceflow.documents.hash_key' => 'base64:'.base64_encode('test-only-document-hash-key-123456')]);
    $failure->assertStatus(500)->assertJsonPath('code', 'internal_error');
    $record($failure);

    $dump = $this->a->run(fn () => collect(['audit_logs', 'audit_log_client_data', 'idempotency_keys', 'notifications'])
        ->map(fn (string $table): string => json_encode(DB::select("select t::text as row from $table t"), JSON_UNESCAPED_UNICODE))
        ->push(json_encode(DB::select('select row_to_json(f)::text as row from failed_jobs f'))));
    $log = (string) file_get_contents($this->stream);

    foreach ([...$numbers, '111.444.777-35', '11144477735', '987.654.321-00', '98765432100'] as $number) {
        foreach ($bodies as $index => $body) {
            expect($body)->not->toContain($number, "response $index");
        }
        expect($log)->not->toContain($number, 'the log')->and($dump->implode(' '))->not->toContain($number, 'audit, idempotency, notifications and failed jobs');
    }
    // the log did record the failure: the test is not vacuous
    expect($log)->toContain('DOCUMENT_HASH_KEY');
});

test('a document is not searchable by the list: the trigram text holds name, trade name, e-mail and phone, never the document', function (): void {
    $text = $this->a->run(fn () => DB::selectOne('select search_text from customers where id = ?', [$this->person])->search_text);

    expect($text)->toBe('maria souza   5511988887777')
        ->and($this->owner->get('/api/v1/customers?search=529982')->json('data'))->toBe([])
        ->and($this->owner->get('/api/v1/customers?search=982.247')->json('data'))->toBe([]);
});
