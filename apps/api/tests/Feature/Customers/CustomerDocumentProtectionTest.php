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
        $response->assertJsonPath('data.document_masked', '***.***.247-**')->assertJsonPath('data.has_document', true);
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
    // many writes with a document in a row: this test is about what the answers and the log hold, not about the budget
    config(['serviceflow.rate_limits.customer_search_per_user_per_minute' => 1000, 'serviceflow.rate_limits.customer_search_per_user_per_hour' => 1000]);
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

test('the search by document has its own low limit per user (10 a minute, 60 an hour): 429 as a problem with Retry-After, a log of the excess without the document, other users unaffected', function (): void {
    $dispatcher = SignedIn::as($this, $this->a, 'dispatcher');
    $codes = [];
    foreach (range(1, 13) as $i) {
        $codes[] = $dispatcher->post('/api/v1/customers/search', ['document' => DOC_CPF])->getStatusCode();
    }

    // the first ten are answered, the others are refused; an invalid document counts as well
    expect(array_slice($codes, 0, 10))->each->toBe(200)->and(array_slice($codes, 10))->each->toBe(429);
    $limited = $dispatcher->post('/api/v1/customers/search', ['document' => '000.000.000-00']);
    $limited->assertStatus(429)->assertHeader('Retry-After')->assertJsonPath('code', 'rate_limited')->assertJsonPath('status', 429);
    expect((int) $limited->headers->get('Retry-After'))->toBeBetween(1, 60)->and($limited->json('retry_after_seconds'))->toBe((int) $limited->headers->get('Retry-After'));
    OpenApiContract::assertOperation($limited, 'searchCustomersByDocument', 429);

    // another user of the same company, and the owner of the other company, have their own count; the rest of the API of the limited user too
    SignedIn::as($this, $this->a, 'administrator')->post('/api/v1/customers/search', ['document' => DOC_CPF])->assertOk();
    $this->owner->post('/api/v1/customers/search', ['document' => DOC_CPF])->assertOk();
    $dispatcher->get('/api/v1/customers')->assertOk();

    // the log: who and where (ids), which limiter, and never the document nor the masked one
    $log = (string) file_get_contents($this->stream);
    $lines = array_values(array_filter(array_map(fn (string $line): array => json_decode($line, true), array_filter(explode("\n", $log))), fn (array $line): bool => $line['message'] === 'auth.rate_limited'));
    expect($lines)->toHaveCount(4)
        ->and($lines[0]['context'])->toMatchArray(['limiter' => 'customer-search', 'user_id' => (string) $this->a->members['dispatcher']->getKey(), 'company_id' => $this->a->id()])
        ->and($log)->not->toContain(DOC_CPF)->not->toContain(DOC_CPF_DIGITS)->not->toContain('982.247');
});

test('the hourly window stops the slow guesser too: 60 an hour, whatever the pace', function (): void {
    config(['serviceflow.rate_limits.customer_search_per_user_per_minute' => 100, 'serviceflow.rate_limits.customer_search_per_user_per_hour' => 8]);
    $dispatcher = SignedIn::as($this, $this->a, 'dispatcher');

    $codes = array_map(fn (int $i): int => $dispatcher->post('/api/v1/customers/search', ['document' => DOC_CPF])->getStatusCode(), range(1, 10));

    expect(array_slice($codes, 0, 8))->each->toBe(200)->and(array_slice($codes, 8))->each->toBe(429);
});

test('with the limit the masked CPF (six unknown digits, a million candidates) is not recoverable in a useful time', function (): void {
    // The mask shows `***.***.247-**`: 1,000,000 candidates remain (it was 1000 with the six digits of BR-CUS-09, found by the review in
    // 126 requests and 45 seconds with the old limit). With 10 a minute and 60 an hour the same walk needs 1,000,000 / 60 hours at the
    // worst, almost two years; here it is counted by the answers.
    $dispatcher = SignedIn::as($this, $this->a, 'dispatcher');
    $answered = 0;
    foreach (range(0, 199) as $candidate) {
        $answered += $dispatcher->post('/api/v1/customers/search', ['document' => sprintf('%03d.982.247-00', $candidate)])->getStatusCode() === 429 ? 0 : 1;
    }

    expect($answered)->toBe(10);
});

/** A valid CPF made from a number (the check digits are the modulus 11 of the Receita Federal). */
function cpfFrom(int $n): string
{
    $base = str_pad((string) $n, 9, '0', STR_PAD_LEFT);
    foreach ([9, 10] as $length) {
        $sum = 0;
        for ($i = 0; $i < $length; $i++) {
            $sum += (int) $base[$i] * ($length + 1 - $i);
        }
        $base .= $sum % 11 < 2 ? 0 : 11 - ($sum % 11);
    }

    return $base;
}

test('the search, the creation and the update of a customer that carry a document share ONE budget of 10 a minute per user', function (): void {
    $dispatcher = SignedIn::as($this, $this->a, 'dispatcher');
    $mine = (string) $dispatcher->post('/api/v1/customers', ['type' => 'individual', 'name' => 'Cliente Descartável', 'phone' => '11977776666'])->json('data.id');
    $create = fn (string $document) => $dispatcher->post('/api/v1/customers', ['type' => 'individual', 'name' => 'Candidato', 'phone' => '11977776666', 'document' => $document]);
    $update = fn (string $document) => $dispatcher->patch("/api/v1/customers/$mine", ['document' => $document]);
    $search = fn (string $document) => $dispatcher->post('/api/v1/customers/search', ['document' => $document]);

    // the oracle: the candidate that is right answers 409 with the id of the customer, the others answer 200
    $hit = $update(DOC_CPF);
    $hit->assertStatus(409)->assertJsonPath('code', 'customer_document_duplicate')->assertJsonPath('existing_customer_id', $this->person);
    $update(cpfFrom(1))->assertOk();
    $update(cpfFrom(2))->assertOk();
    // three uses of the budget so far: 3 more searches, then 3 creations, then one more update make ten
    foreach ([cpfFrom(3), cpfFrom(4), cpfFrom(5)] as $document) {
        $search($document)->assertOk();
    }
    foreach ([cpfFrom(6), cpfFrom(7), cpfFrom(8)] as $document) {
        $create($document)->assertCreated();
    }
    $update(cpfFrom(9))->assertOk();

    // the eleventh, on any of the three routes, is refused with the same problem, and the numbers that are invalid count too
    foreach ([$search(cpfFrom(10)), $create(cpfFrom(11)), $update(cpfFrom(12)), $update('000.000.000-00'), $create('abc')] as $refused) {
        $refused->assertStatus(429)->assertHeader('Retry-After')->assertJsonPath('code', 'rate_limited');
    }
    OpenApiContract::assertOperation($update(cpfFrom(13)), 'updateCustomer', 429);
    OpenApiContract::assertOperation($create(cpfFrom(14)), 'createCustomer', 429);

    // what carries no document is not counted: the same user still creates and edits customers
    $dispatcher->post('/api/v1/customers', ['type' => 'individual', 'name' => 'Sem documento', 'phone' => '11977776666'])->assertCreated();
    $dispatcher->patch("/api/v1/customers/$mine", ['name' => 'Outro nome'])->assertOk();
    $dispatcher->patch("/api/v1/customers/$mine", ['document' => null])->assertOk();
    $dispatcher->get("/api/v1/customers/$mine")->assertOk();

    // the budget is per user: the Owner has his own, and a read by the list is never an oracle
    $this->owner->patch("/api/v1/customers/$mine", ['document' => cpfFrom(15)])->assertOk();
    // the excess is logged with who and where, never the number
    $log = (string) file_get_contents($this->stream);
    $lines = array_values(array_filter(array_map(fn (string $line): array => json_decode($line, true), array_filter(explode("\n", $log))), fn (array $line): bool => $line['message'] === 'auth.rate_limited'));
    expect(count($lines))->toBeGreaterThanOrEqual(7)->and($lines[0]['context'])->toMatchArray(['limiter' => 'customer-search', 'company_id' => $this->a->id()])
        ->and($log)->not->toContain(DOC_CPF_DIGITS)->not->toContain(cpfFrom(10))->not->toContain(cpfFrom(11));
});
