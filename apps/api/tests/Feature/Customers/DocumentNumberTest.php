<?php

use App\Modules\Customers\Documents\DocumentHasher;
use App\Modules\Customers\Documents\DocumentNumber;
use App\Modules\Tenancy\TenantContext;
use App\Support\PhoneNumber;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Validation\ValidationException;
use Tests\Support\Tenants;

// US-CUS-02 (BR-CUS-02, BR-CUS-03, BR-CUS-04) and US-CUS-03 (BR-CUS-09): the check digits of the CPF, the numeric and the alphanumeric
// CNPJ, the mask, the blind hash that differs per company, and the phone normalization of BR-CUS-06.

uses(DatabaseTransactions::class);

test('CPF: valid numbers pass, a wrong check digit, a repeated sequence and a wrong size do not', function (string $cpf, bool $valid): void {
    expect(DocumentNumber::isValidCpf(DocumentNumber::normalize($cpf)))->toBe($valid);
})->with([
    'the number of the acceptance criteria' => ['529.982.247-25', true],
    'unmasked' => ['52998224725', true],
    'the classic example' => ['123.456.789-09', true],
    'a wrong first digit' => ['529.982.247-35', false],
    'a wrong second digit' => ['529.982.247-26', false],
    'a repeated sequence' => ['111.111.111-11', false],
    'zeros' => ['000.000.000-00', false],
    'too short' => ['12345', false],
    'too long' => ['529.982.247-255', false],
    'letters' => ['529.982.24A-25', false],
]);

test('CNPJ: the numeric CNPJ keeps its modulus 11, a wrong digit or a repeated sequence fails', function (string $cnpj, bool $valid): void {
    expect(DocumentNumber::isValidCnpj(DocumentNumber::normalize($cnpj)))->toBe($valid);
})->with([
    'the number of the acceptance criteria' => ['11.222.333/0001-81', true],
    'the number of the contract example' => ['12.345.678/0001-95', true],
    'a wrong second digit' => ['11.222.333/0001-82', false],
    'a wrong first digit' => ['11.222.333/0001-91', false],
    'zeros' => ['00.000.000/0000-00', false],
    'a repeated sequence' => ['11.111.111/1111-11', false],
    'too short' => ['11.222.333/0001', false],
    'a CPF' => ['529.982.247-25', false],
]);

test('the alphanumeric CNPJ uses the same modulus 11 with ASCII minus 48 for each character (Receita Federal FAQ example 12.ABC.345/01DE-35)', function (string $cnpj, bool $valid): void {
    expect(DocumentNumber::isValidCnpj(DocumentNumber::normalize($cnpj)))->toBe($valid);
})->with([
    'the example of the Receita Federal' => ['12.ABC.345/01DE-35', true],
    'lower case letters are the same number' => ['12.abc.345/01de-35', true],
    'a wrong first digit' => ['12.ABC.345/01DE-45', false],
    'a wrong second digit' => ['12.ABC.345/01DE-36', false],
    'letters in the check digits are not allowed' => ['12.ABC.345/01DE-AB', false],
    'a repeated letter' => ['AA.AAA.AAA/AAAA-00', false],
    'a symbol' => ['12.AB*.345/01DE-35', false],
]);

test('the document of a customer type: CPF for a person, CNPJ for a business, each failure is a code and never the value', function (): void {
    $code = function (string $type, string $raw): ?string {
        try {
            DocumentNumber::forCustomerType($type, $raw);

            return null;
        } catch (ValidationException $e) {
            expect(json_encode($e->errors()))->not->toContain(preg_replace('/\D/', '', $raw) ?: 'x');

            return $e->errors()['document'][0];
        }
    };

    expect($code('individual', '529.982.247-25'))->toBeNull()
        ->and($code('company', '11.222.333/0001-81'))->toBeNull()
        ->and($code('individual', '11.222.333/0001-81'))->toBe('document_type_mismatch')
        ->and($code('company', '529.982.247-25'))->toBe('document_type_mismatch')
        ->and($code('individual', '111.111.111-11'))->toBe('document_invalid')
        ->and($code('individual', '529.982.247-26'))->toBe('document_invalid')
        ->and($code('individual', '12345'))->toBe('document_invalid')
        ->and($code('company', '11.222.333/0001-82'))->toBe('document_invalid');
});

test('BR-CUS-09: the mask shows the middle and hides the start and the check digits; the formatted value is the readable one', function (): void {
    $cpf = DocumentNumber::tryParse('529.982.247-25');
    $cnpj = DocumentNumber::tryParse('12.345.678/0001-95');
    $alpha = DocumentNumber::tryParse('12ABC34501DE35');

    expect($cpf->masked())->toBe('***.***.247-**')
        ->and($cpf->formatted())->toBe('529.982.247-25')
        ->and($cpf->kind)->toBe('cpf')
        ->and($cnpj->masked())->toBe('**.***.678/0001-**')
        ->and($cnpj->formatted())->toBe('12.345.678/0001-95')
        ->and($alpha->masked())->toBe('**.***.345/01DE-**')
        ->and($alpha->formatted())->toBe('12.ABC.345/01DE-35')
        ->and($alpha->kind)->toBe('cnpj')
        ->and(DocumentNumber::tryParse('529.982.247-26'))->toBeNull();
});

test('BR-CUS-04 and ISO-28: the blind hash is an HMAC of company and document under its own key, different in every company', function (): void {
    $a = Tenants::create('Empresa A');
    $b = Tenants::create('Empresa B');
    $document = DocumentNumber::tryParse('529.982.247-25');

    $hashA = app(TenantContext::class)->run($a->id(), fn () => app(DocumentHasher::class)->hash($document));
    $hashB = app(TenantContext::class)->run($b->id(), fn () => app(DocumentHasher::class)->hash($document));
    $again = app(TenantContext::class)->run($a->id(), fn () => app(DocumentHasher::class)->hash($document));
    $key = (string) base64_decode(substr((string) config('serviceflow.documents.hash_key'), 7), true);

    expect($hashA)->toHaveLength(64)->not->toBe($hashB)->toBe($again)
        ->and($hashA)->toBe(hash_hmac('sha256', $a->id().':52998224725', $key))
        ->and($key)->not->toBe((string) base64_decode(substr((string) config('app.key'), 7), true))
        ->and($hashA)->not->toContain('52998224725');
});

test('a missing key fails loudly and never names a value', function (): void {
    $tenant = Tenants::create('Empresa A');
    config(['serviceflow.documents.hash_key' => null]);

    expect(fn () => app(TenantContext::class)->run($tenant->id(), fn () => app(DocumentHasher::class)->hash(DocumentNumber::tryParse('529.982.247-25'))))
        ->toThrow(RuntimeException::class, 'DOCUMENT_HASH_KEY is not configured.');
});

test('BR-CUS-06: phones are digits with the country code; a national number gets 55, a + number keeps its own code', function (): void {
    expect(PhoneNumber::normalize('(11) 99999-0000'))->toBe('5511999990000')
        ->and(PhoneNumber::normalize('11 3333-4444'))->toBe('551133334444')
        ->and(PhoneNumber::normalize('+55 11 99999-0000'))->toBe('5511999990000')
        ->and(PhoneNumber::normalize('5511999990000'))->toBe('5511999990000')
        ->and(PhoneNumber::normalize('+1 (415) 555-0123'))->toBe('14155550123')
        ->and(PhoneNumber::normalize('  '))->toBeNull()
        ->and(PhoneNumber::normalize(null))->toBeNull()
        ->and(PhoneNumber::isValid('(11) 99999-0000'))->toBeTrue()
        ->and(PhoneNumber::isValid('+1 415 555 0123'))->toBeTrue()
        ->and(PhoneNumber::isValid('1234'))->toBeFalse()
        ->and(PhoneNumber::isValid('call me'))->toBeFalse()
        ->and(PhoneNumber::isValid('1234567890123456'))->toBeFalse();
});
