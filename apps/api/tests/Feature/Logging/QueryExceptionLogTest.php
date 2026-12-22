<?php

use App\Modules\Tenancy\TenantContext;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\Support\ResetValkey;
use Tests\Support\SignedIn;
use Tests\Support\Tenants;

// NFR-OBS-01, BR-SEC-04: a database error is logged with its class, the SQLSTATE and the SQL with `?`, never with the values
// bound to it and never with the DETAIL or CONTEXT lines of PostgreSQL (they carry the failing row). A real SQL error: a customer
// with a type that its CHECK refuses, written with an internal note that holds a phone number and an e-mail.

uses(DatabaseTransactions::class);

const NOTE_PHONE = '(11) 98888-7777';
const NOTE_EMAIL = 'cliente.secreto@example.test';

beforeEach(function (): void {
    ResetValkey::sessionsAndLimits();
    $this->stream = tempnam(sys_get_temp_dir(), 'sf-sql-log-');
    config(['logging.default' => 'json', 'logging.channels.json.handler_with.stream' => $this->stream]);
    $this->a = Tenants::create('Empresa A');
    $this->owner = SignedIn::as($this, $this->a, 'owner');
});

afterEach(function (): void {
    @unlink($this->stream);
});

/** @return list<array<string, mixed>> the JSON lines the log wrote */
function loggedLines(string $stream): array
{
    return array_map(fn (string $line): array => json_decode($line, true, flags: JSON_THROW_ON_ERROR), array_values(array_filter(explode("\n", (string) file_get_contents($stream)))));
}

test('a CHECK violation while saving a customer note with a phone and an e-mail is a 500 problem and a log line with no value, no DETAIL, no CONTEXT', function (): void {
    Route::middleware(['stateful', 'auth', 'tenant'])->post('/api/v1/__probe/bad-customer', function (Request $request) {
        DB::insert(
            "insert into customers (id, company_id, type, name, email, phone, internal_notes, created_by) values (?, ?, 'not-a-type', 'Cliente Sondagem', ?, ?, ?, ?)",
            [(string) Str::uuid7(), app(TenantContext::class)->id(), NOTE_EMAIL, '11988887777', 'Ligar para '.NOTE_PHONE.' ou escrever para '.NOTE_EMAIL, $request->user()->getKey()],
        );
    });

    $response = $this->owner->post('/api/v1/__probe/bad-customer');

    $response->assertStatus(500)->assertJsonPath('code', 'internal_error');
    $log = (string) file_get_contents($this->stream);
    // the test is not vacuous: the failure is in the log, as a SQLSTATE of the CHECK, with the SQL and its placeholders
    expect($log)->toContain('23514')->toContain('insert into customers')->toContain('values (?, ?');
    foreach ([NOTE_EMAIL, NOTE_PHONE, '98888-7777', '11988887777', 'Cliente Sondagem', 'Ligar para', 'DETAIL', 'Failing row', 'CONTEXT'] as $value) {
        expect($log)->not->toContain($value, "the log holds `$value`");
    }

    $line = collect(loggedLines($this->stream))->first(fn (array $record): bool => ($record['context']['sqlstate'] ?? null) === '23514');
    expect($line)->not->toBeNull()->and($line['level'])->toBe('error')->and($line['request_id'])->not->toBeNull()
        ->and($line['context']['exception_class'])->toBe(QueryException::class)
        ->and($line['context']['sql'])->toStartWith('insert into customers');
});

test('any other QueryException, reported through the handler, is logged the same way (the worker of the queue uses the same handler)', function (): void {
    $report = fn (Throwable $e) => app(ExceptionHandler::class)->report($e);

    try {
        DB::select('select * from customers where email = ? and cast(? as integer) = 1', ['segredo@example.test', 'texto-que-nao-e-numero']);
    } catch (QueryException $e) {
        $report($e);
    }

    $log = (string) file_get_contents($this->stream);
    expect($log)->toContain('22P02')->toContain('cast(? as integer)')->not->toContain('segredo@example.test')->not->toContain('texto-que-nao-e-numero');
});
