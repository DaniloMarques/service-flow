<?php

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Route;
use Tests\Support\Browser;
use Tests\Support\OpenApiContract;
use Tests\Support\ResetValkey;
use Tests\Support\Tenants;

// BR-SEC-02, ISO-53, ISO-73: the limits of the contract, in their own Valkey logical database, per IP, per
// e-mail (hashed), per user and per company. 429 always carries Retry-After and retry_after_seconds.

uses(DatabaseTransactions::class);

beforeEach(function (): void {
    ResetValkey::sessionsAndLimits();
    $this->tenant = Tenants::create('Empresa Limites');
    $this->email = $this->tenant->owner->email;
});

function loginAttempt(Browser $browser, string $email, string $password = 'wrong-password-123456', string $ip = '203.0.113.10')
{
    return $browser->post('/api/v1/auth/login', ['email' => $email, 'password' => $password], ['X-Forwarded-For' => $ip]);
}

test('login: 5 attempts per minute per e-mail and IP, the 6th is a 429 with Retry-After', function (): void {
    $browser = new Browser($this);
    $browser->csrf();

    foreach (range(1, 5) as $i) {
        loginAttempt($browser, $this->email)->assertStatus(422);
    }
    $sixth = loginAttempt($browser, $this->email);

    $sixth->assertStatus(429)->assertHeader('Retry-After')->assertJsonPath('code', 'rate_limited');
    OpenApiContract::assertResponse($sixth, 'POST', '/auth/login', 429);

    // Even the right password is refused while the limit holds (429 first)
    loginAttempt($browser, $this->email, 'fictitious-password-123')->assertStatus(429);
});

test('login: another e-mail from the same IP is still served, until the 20 per minute per IP limit', function (): void {
    $browser = new Browser($this);
    $browser->csrf();

    foreach (range(1, 4) as $person) {
        foreach (range(1, 5) as $i) {
            loginAttempt($browser, "person$person@example.test")->assertStatus(422);
        }
    }

    loginAttempt($browser, 'person5@example.test')->assertStatus(429);
    // A different IP is a different counter
    loginAttempt($browser, 'person5@example.test', ip: '203.0.113.99')->assertStatus(422);
});

test('login: 10 failures in 15 minutes lock the pair for 15 minutes, even with the right password', function (): void {
    config(['serviceflow.rate_limits.login_per_email_ip_per_minute' => 1000, 'serviceflow.rate_limits.login_per_ip_per_minute' => 1000]);
    $browser = new Browser($this);
    $browser->csrf();

    foreach (range(1, 10) as $i) {
        loginAttempt($browser, $this->email)->assertStatus(422);
    }

    $locked = loginAttempt($browser, $this->email, 'fictitious-password-123');
    $locked->assertStatus(429);
    expect((int) $locked->headers->get('Retry-After'))->toBeBetween(890, 900);

    // Another e-mail from the same IP is not locked by this pair
    loginAttempt($browser, 'someone-else@example.test')->assertStatus(422);
});

test('login: a successful sign in clears the failure count, so scattered mistakes never lock', function (): void {
    config(['serviceflow.rate_limits.login_per_email_ip_per_minute' => 1000, 'serviceflow.rate_limits.login_per_ip_per_minute' => 1000]);
    $browser = new Browser($this);
    $browser->csrf();

    foreach ([9, 9] as $failures) {
        foreach (range(1, $failures) as $i) {
            loginAttempt($browser, $this->email)->assertStatus(422);
        }
        loginAttempt($browser, $this->email, 'fictitious-password-123')->assertOk();
        $browser->post('/api/v1/auth/logout');
    }
});

test('limiter keys live in their own logical database and hold no e-mail address', function (): void {
    $browser = new Browser($this);
    $browser->csrf();
    loginAttempt($browser, 'private.person@example.test')->assertStatus(422);

    $limiterKeys = Redis::connection('limiter')->keys('*');
    $sessionKeys = Redis::connection('session')->keys('*');

    expect($limiterKeys)->not->toBeEmpty()
        ->and(implode(' ', $limiterKeys))->not->toContain('private.person')->not->toContain('@')
        ->and(implode(' ', $limiterKeys))->toContain('203.0.113.10')
        ->and(implode(' ', $sessionKeys))->not->toContain('rl:');
});

test('forgot-password: 3 per hour per e-mail and 10 per hour per IP, all answered 202 until the limit', function (): void {
    Queue::fake();
    $browser = new Browser($this);
    $browser->csrf();

    foreach (range(1, 3) as $i) {
        $ok = $browser->post('/api/v1/auth/forgot-password', ['email' => $this->email], ['X-Forwarded-For' => '198.51.100.1']);
        $ok->assertStatus(202);
        OpenApiContract::assertResponse($ok, 'POST', '/auth/forgot-password', 202);
    }
    $limited = $browser->post('/api/v1/auth/forgot-password', ['email' => $this->email], ['X-Forwarded-For' => '198.51.100.1']);
    $limited->assertStatus(429)->assertHeader('Retry-After');
    OpenApiContract::assertResponse($limited, 'POST', '/auth/forgot-password', 429);

    // The e-mail limit is per address: other addresses from the same IP pass, until the IP limit (10 in total)
    foreach (range(1, 7) as $i) {
        $browser->post('/api/v1/auth/forgot-password', ['email' => "user$i@example.test"], ['X-Forwarded-For' => '198.51.100.1'])->assertStatus(202);
    }
    $browser->post('/api/v1/auth/forgot-password', ['email' => 'user8@example.test'], ['X-Forwarded-For' => '198.51.100.1'])->assertStatus(429);
});

test('reset-password: 10 per hour per IP', function (): void {
    $browser = new Browser($this);
    $browser->csrf();
    $payload = ['token' => str_repeat('a', 40), 'email' => 'x@example.test', 'password' => 'a long and unusual passphrase 42'];

    foreach (range(1, 10) as $i) {
        $browser->post('/api/v1/auth/reset-password', $payload, ['X-Forwarded-For' => '198.51.100.2'])->assertStatus(422)->assertJsonPath('code', 'reset_token_invalid');
    }
    $browser->post('/api/v1/auth/reset-password', $payload, ['X-Forwarded-For' => '198.51.100.2'])->assertStatus(429);
    $browser->post('/api/v1/auth/reset-password', $payload, ['X-Forwarded-For' => '198.51.100.3'])->assertStatus(422);
});

test('register-company: 5 per hour per IP', function (): void {
    $browser = new Browser($this);
    foreach (range(1, 5) as $i) {
        $browser->csrf();
        $browser->post('/api/v1/auth/register-company', ['company_name' => "Co $i", 'name' => "Owner $i", 'email' => "owner$i@example.test", 'password' => 'a long and unusual passphrase 42'], ['X-Forwarded-For' => '198.51.100.4'])->assertCreated();
    }
    $limited = $browser->post('/api/v1/auth/register-company', ['company_name' => 'Co 6', 'name' => 'Owner 6', 'email' => 'owner6@example.test', 'password' => 'a long and unusual passphrase 42'], ['X-Forwarded-For' => '198.51.100.4']);
    $limited->assertStatus(429);
    OpenApiContract::assertResponse($limited, 'POST', '/auth/register-company', 429);
});

test('csrf-cookie: 60 per minute per IP, and the 429 sets no cookie', function (): void {
    config(['serviceflow.rate_limits.api_anonymous_per_ip_per_minute' => 3]);
    $browser = new Browser($this);

    foreach (range(1, 3) as $i) {
        $browser->get('/sanctum/csrf-cookie', ['X-Forwarded-For' => '198.51.100.5'])->assertStatus(204);
    }
    $limited = $browser->get('/sanctum/csrf-cookie', ['X-Forwarded-For' => '198.51.100.5']);
    $limited->assertStatus(429)->assertHeader('Retry-After');
    expect($limited->baseResponse->headers->getCookies())->toBe([]);
    OpenApiContract::assertResponse($limited, 'GET', '/sanctum/csrf-cookie', 429);
});

test('authenticated API: per user limit, evaluated after the 401 check', function (): void {
    config(['serviceflow.rate_limits.api_authenticated_per_user_per_minute' => 3]);
    $other = $this->tenant->addMember('administrator');
    $browser = new Browser($this);
    $second = new Browser($this);
    $browser->login($this->email, 'fictitious-password-123')->assertOk();
    $second->login($other->email, 'password')->assertOk();

    foreach (range(1, 3) as $i) {
        $browser->get('/api/v1/auth/me')->assertOk();
    }
    $limited = $browser->get('/api/v1/auth/me');
    $limited->assertStatus(429)->assertHeader('Retry-After');
    OpenApiContract::assertResponse($limited, 'GET', '/auth/me', 429);

    $second->get('/api/v1/auth/me')->assertOk();
    // Anonymous requests to the same route are a 401, never a 429 charged to a user
    (new Browser($this))->get('/api/v1/auth/me')->assertStatus(401);
});

test('ISO-53: the invitation limit is per company (50 per hour), the other company keeps sending', function (): void {
    config(['serviceflow.rate_limits.invitation_send_per_company_per_hour' => 3]);
    $b = Tenants::create('Empresa B');
    Route::middleware(['stateful', 'auth', 'tenant', 'limit-company:invitation-send'])
        ->post('/api/v1/__probe/invitations', fn (Request $request) => response()->json(['data' => 'sent'], 201));

    $a = new Browser($this);
    $bBrowser = new Browser($this);
    $a->login($this->email, 'fictitious-password-123')->assertOk();
    $bBrowser->login($b->owner->email, 'fictitious-password-123')->assertOk();

    foreach (range(1, 3) as $i) {
        $a->post('/api/v1/__probe/invitations')->assertCreated();
    }
    $a->post('/api/v1/__probe/invitations')->assertStatus(429)->assertHeader('Retry-After');
    $bBrowser->post('/api/v1/__probe/invitations')->assertCreated();
});
