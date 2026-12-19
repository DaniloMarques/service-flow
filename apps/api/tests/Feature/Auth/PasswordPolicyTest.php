<?php

use App\Modules\Identity\Support\CommonPasswords;
use App\Modules\Identity\Support\PwnedPasswords;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Tests\Support\Browser;
use Tests\Support\ResetValkey;
use Tests\Support\Tenants;

// BR-USR-07, ADR-0016: at least 12 characters, no composition rules, local common list always on, the
// external breached password lookup OFF by default, fail-open with a warning when enabled. No test touches the internet.

uses(DatabaseTransactions::class);

beforeEach(function (): void {
    ResetValkey::sessionsAndLimits();
    config(['serviceflow.rate_limits.register_company_per_ip_per_hour' => 1000]);
    CommonPasswords::flush();
});

function register(TestCase $test, string $password, string $email = 'policy@example.test')
{
    $browser = new Browser($test);
    $browser->csrf();

    return $browser->post('/api/v1/auth/register-company', ['company_name' => 'Policy Co', 'name' => 'Policy Owner', 'email' => $email, 'password' => $password]);
}

test('length: 11 characters are refused, 12 pass, with no composition rule', function (): void {
    register($this, 'abcdefghijk')->assertStatus(422)->assertJsonPath('errors.password.0.code', 'password_too_short');
    register($this, 'zqxjkvbnmwpl', 'twelve@example.test')->assertCreated();
    // Only lowercase letters, nothing else required
    register($this, 'plain lowercase words', 'lower@example.test')->assertCreated();
});

test('length counts characters, not bytes', function (): void {
    register($this, str_repeat('é', 11))->assertStatus(422)->assertJsonPath('errors.password.0.code', 'password_too_short');
    register($this, str_repeat('é', 6).str_repeat('ü', 6), 'unicode@example.test')->assertStatus(201);
});

test('common passwords of the local list are refused whatever their case', function (): void {
    foreach (['minhasenha123', 'PASSWORD123456', 'Qwertyuiop123', 'serviceflow2026'] as $password) {
        register($this, $password)->assertStatus(422)->assertJsonPath('errors.password.0.code', 'password_too_common');
    }
});

test('obvious patterns are refused: repetition and straight runs', function (): void {
    foreach (['aaaaaaaaaaaa', 'abababababab', '123123123123', 'zyxwvutsrqpo', 'abcdefghijkl'] as $password) {
        register($this, $password)->assertStatus(422)->assertJsonPath('errors.password.0.code', 'password_too_common');
    }
});

test('the maximum is 128 characters', function (): void {
    register($this, str_repeat('a1b2', 33))->assertStatus(422)->assertJsonPath('errors.password.0.code', 'too_long');
    register($this, substr(str_repeat('a1b2 c3d4 ', 13), 0, 128), 'max@example.test')->assertCreated();
});

test('the same policy applies to the change of password and to the reset', function (): void {
    $tenant = Tenants::create('Empresa Politica');
    $browser = new Browser($this);
    $browser->login($tenant->owner->email, 'fictitious-password-123')->assertOk();

    $browser->put('/api/v1/auth/me/password', ['current_password' => 'fictitious-password-123', 'password' => 'short'])
        ->assertStatus(422)->assertJsonPath('errors.password.0.code', 'password_too_short');
    $browser->put('/api/v1/auth/me/password', ['current_password' => 'fictitious-password-123', 'password' => 'minhasenha123'])
        ->assertStatus(422)->assertJsonPath('errors.password.0.code', 'password_too_common');
    $browser->put('/api/v1/auth/me/password', ['current_password' => 'not the current one', 'password' => 'a long and unusual passphrase 42'])
        ->assertStatus(422)->assertJsonPath('errors.current_password.0.code', 'current_password_invalid');

    (new Browser($this))->csrf();
    $anonymous = new Browser($this);
    $anonymous->csrf();
    $anonymous->post('/api/v1/auth/reset-password', ['token' => str_repeat('a', 40), 'email' => $tenant->owner->email, 'password' => 'qwerty123456'])
        ->assertStatus(422)->assertJsonPath('errors.password.0.code', 'password_too_common');
});

test('the external breached password lookup is off by default and no request leaves the server', function (): void {
    Http::fake();

    expect(config('serviceflow.passwords.pwned.enabled'))->toBeFalse();
    register($this, 'zqxjkvbnmwpl')->assertCreated();

    Http::assertNothingSent();
});

test('enabled, only the first 5 characters of the SHA-1 are sent, and a hit is a password_compromised error', function (): void {
    config(['serviceflow.passwords.pwned.enabled' => true]);
    $password = 'correct horse battery 2026';
    $sha1 = strtoupper(sha1($password));
    Http::fake([
        'api.pwnedpasswords.com/*' => Http::response(substr($sha1, 5).":42\r\n0018A45C4D1DEF81644B54AB7F969B88D65:3\r\n", 200),
    ]);

    register($this, $password)->assertStatus(422)->assertJsonPath('errors.password.0.code', 'password_compromised');

    Http::assertSent(fn ($request) => $request->url() === 'https://api.pwnedpasswords.com/range/'.substr($sha1, 0, 5)
        && ! str_contains($request->url(), $password) && ! str_contains($request->url(), substr($sha1, 5)));
});

test('enabled, a password that is not in the response passes', function (): void {
    config(['serviceflow.passwords.pwned.enabled' => true]);
    Http::fake(['api.pwnedpasswords.com/*' => Http::response("0018A45C4D1DEF81644B54AB7F969B88D65:3\r\n", 200)]);

    register($this, 'another unusual passphrase 99')->assertCreated();
});

test('enabled but the service fails: fail-open with a warning that carries no password, hash or e-mail', function (): void {
    config(['serviceflow.passwords.pwned.enabled' => true]);
    Http::fake(['api.pwnedpasswords.com/*' => Http::response('down', 503)]);
    Log::spy();

    expect(app(PwnedPasswords::class)->isCompromised('whatever passphrase 123'))->toBeFalse();

    Log::shouldHaveReceived('warning')->once()->withArgs(function (string $message, array $context): bool {
        return $message === 'passwords.pwned_lookup_failed' && array_keys($context) === ['exception'];
    });
});
