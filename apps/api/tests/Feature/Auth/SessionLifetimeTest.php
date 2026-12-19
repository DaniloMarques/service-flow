<?php

use App\Modules\Identity\Models\CompanyUser;
use App\Modules\Identity\Models\RememberToken;
use Carbon\CarbonImmutable;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Tests\Support\Browser;
use Tests\Support\ResetValkey;
use Tests\Support\Tenants;

// Session lifetime with a simulated clock (travel): 2 h idle, 12 h absolute, "remember me" for 30 days counted from the
// ISSUE of the device token and never renewed, per device logout, password change and link deactivation.
// "Idle time passes" is simulated by deleting the session from Valkey (what its TTL does); the clock moves with travel.

uses(DatabaseTransactions::class);

const SECRET = 'fictitious-password-123';

beforeEach(function (): void {
    ResetValkey::sessionsAndLimits();
    $this->tenant = Tenants::create('Empresa Sessao');
    $this->email = $this->tenant->owner->email;
    $this->me = fn (Browser $browser) => $browser->get('/api/v1/auth/me');
});

afterEach(function (): void {
    $this->travelBack();
});

test('the session lives in Valkey with a TTL of the idle time (2 h)', function (): void {
    (new Browser($this))->login($this->email, SECRET);

    $keys = Redis::connection('session')->keys('*');
    expect($keys)->toHaveCount(1)
        ->and(config('session.driver'))->toBe('redis')
        ->and(config('session.lifetime'))->toBe(120)
        ->and(Redis::connection('session')->ttl(Str::after($keys[0], (string) config('database.redis.options.prefix'))))->toBeBetween(7190, 7200);
});

test('without remember me: idle time ends the session (session_expired), the cookie is not enough', function (): void {
    $browser = new Browser($this);
    $browser->login($this->email, SECRET);
    ($this->me)($browser)->assertOk();

    $browser->idleTimePasses();

    ($this->me)($browser)->assertUnauthorized()->assertJsonPath('code', 'session_expired');
    // The answer does not repeat: the next call is an ordinary "not signed in".
    ($this->me)($browser)->assertUnauthorized()->assertJsonPath('code', 'unauthenticated');
});

test('without remember me: 12 h absolute, and keep-alive never moves it', function (): void {
    $browser = new Browser($this);
    $login = $browser->login($this->email, SECRET);
    $absolute = $login->json('data.session.absolute_expires_at');

    $this->travel(11)->hours();
    $keep = $browser->post('/api/v1/auth/session/keep-alive');
    $keep->assertOk()->assertJsonPath('data.absolute_expires_at', $absolute)->assertJsonPath('data.remember', false);
    ($this->me)($browser)->assertOk();

    $this->travel(59)->minutes();
    ($this->me)($browser)->assertOk();

    $this->travel(2)->minutes();
    ($this->me)($browser)->assertUnauthorized()->assertJsonPath('code', 'session_expired');
    // And there is nothing to restore it from.
    ($this->me)($browser)->assertUnauthorized()->assertJsonPath('code', 'unauthenticated');
});

test('remember me: the device token is issued for exactly 30 days and only its hash is stored', function (): void {
    $browser = new Browser($this);
    $login = $browser->login($this->email, SECRET, remember: true);

    $login->assertJsonPath('data.session.remember', true);
    $rememberCookie = $browser->cookie('serviceflow_remember');
    expect($rememberCookie)->not->toBeNull();

    $row = RememberToken::query()->where('user_id', $this->tenant->owner->getKey())->sole();
    expect($row->expires_at->diffInDays($row->issued_at, absolute: true))->toBe(30.0)
        ->and(strtotime($login->json('data.session.absolute_expires_at')))->toBe($row->expires_at->getTimestamp());

    [, $secret] = explode('.', CookieValuePrefix::remove(app('encrypter')->decrypt(rawurldecode($rememberCookie), false)), 2);
    expect($row->token_hash)->toBe(hash('sha256', $secret))->and($row->token_hash)->not->toContain($secret);
});

test('remember me: day 29 restores the session without a password, day 31 does not', function (): void {
    $browser = new Browser($this);
    $login = $browser->login($this->email, SECRET, remember: true);
    $absolute = $login->json('data.session.absolute_expires_at');

    // Day 29: the server side session is long gone, the device cookie is not.
    $this->travel(29)->days();
    $browser->idleTimePasses();
    $restored = ($this->me)($browser);
    $restored->assertOk()->assertJsonPath('data.user.email', $this->email)->assertJsonPath('data.session.remember', true);
    // Inherited issue time: the limit did not move, even though the session is new.
    $restored->assertJsonPath('data.session.absolute_expires_at', $absolute);

    // Day 29 and a half, another idle gap: restored again, the same absolute limit.
    $this->travel(12)->hours();
    $browser->idleTimePasses();
    ($this->me)($browser)->assertOk()->assertJsonPath('data.session.absolute_expires_at', $absolute);

    // Day 31: the token expired. The old cookie answers session_expired and is dropped.
    $this->travel(36)->hours();
    $browser->idleTimePasses();
    ($this->me)($browser)->assertUnauthorized()->assertJsonPath('code', 'session_expired');
    expect($browser->cookie('serviceflow_remember'))->toBeNull();
});

test('remember me: a restored session still obeys the 30 day limit while it is alive (no sliding window)', function (): void {
    $browser = new Browser($this);
    $browser->login($this->email, SECRET, remember: true);

    $this->travel(29)->days();
    $browser->idleTimePasses();
    ($this->me)($browser)->assertOk();

    // The new session is used continuously (never idle) and crosses day 30: it ends, it does not slide.
    $this->travel(23)->hours();
    ($this->me)($browser)->assertOk();
    $this->travel(2)->hours();
    ($this->me)($browser)->assertUnauthorized()->assertJsonPath('code', 'session_expired');
});

test('remember me is per device: logging out of one does not sign out the other', function (): void {
    $phone = new Browser($this);
    $laptop = new Browser($this);
    $phone->login($this->email, SECRET, remember: true);
    $laptop->login($this->email, SECRET, remember: true);
    expect(RememberToken::query()->where('user_id', $this->tenant->owner->getKey())->count())->toBe(2);

    $phone->post('/api/v1/auth/logout')->assertNoContent();

    expect(RememberToken::query()->where('user_id', $this->tenant->owner->getKey())->count())->toBe(1);
    $laptop->idleTimePasses();
    ($this->me)($laptop)->assertOk();

    // The phone's old device cookie is not accepted any more.
    $stale = new Browser($this);
    $stale->csrf();
    $rememberCookie = $phone->cookie('serviceflow_remember');
    expect($rememberCookie)->toBeNull();
});

test('a revoked device cookie answers session_revoked', function (): void {
    $browser = new Browser($this);
    $browser->login($this->email, SECRET, remember: true);
    RememberToken::query()->where('user_id', $this->tenant->owner->getKey())->delete();

    $browser->idleTimePasses();
    ($this->me)($browser)->assertUnauthorized()->assertJsonPath('code', 'session_revoked');
});

test('a guessed secret does not restore anything', function (): void {
    $browser = new Browser($this);
    $browser->login($this->email, SECRET, remember: true);
    $row = RememberToken::query()->where('user_id', $this->tenant->owner->getKey())->sole();

    $forged = new Browser($this);
    $forged->csrf();
    $forged->setCookie('serviceflow_remember', encrypt(CookieValuePrefix::create('serviceflow_remember', app('encrypter')->getKey()).$row->getKey().'.not-the-secret', false));
    ($this->me)($forged)->assertUnauthorized()->assertJsonPath('code', 'session_revoked');
});

test('password change signs out every other session and every remembered device, and keeps the current one', function (): void {
    $current = new Browser($this);
    $phone = new Browser($this);
    $plain = new Browser($this);
    $current->login($this->email, SECRET, remember: true);
    $phone->login($this->email, SECRET, remember: true);
    $plain->login($this->email, SECRET);
    $tokenBefore = $current->cookie('XSRF-TOKEN');

    $current->put('/api/v1/auth/me/password', ['current_password' => SECRET, 'password' => 'another-fictitious-passphrase-1'])->assertNoContent();

    expect(RememberToken::query()->where('user_id', $this->tenant->owner->getKey())->count())->toBe(0)
        ->and($current->cookie('XSRF-TOKEN'))->not->toBe($tokenBefore);

    ($this->me)($current)->assertOk();
    ($this->me)($phone)->assertUnauthorized()->assertJsonPath('code', 'session_revoked');
    ($this->me)($plain)->assertUnauthorized()->assertJsonPath('code', 'session_revoked');

    // A remembered device whose session was idle gets the same verdict, and the old password is dead.
    $phone2 = new Browser($this);
    $phone2->login($this->email, 'another-fictitious-passphrase-1', remember: true)->assertOk();
    $phone2->idleTimePasses();
    ($this->me)($phone2)->assertOk();
    (new Browser($this))->login($this->email, SECRET)->assertStatus(422);
});

test('deactivating the link ends the session on the next request and blocks the remembered device (BR-USR-06)', function (): void {
    $plain = new Browser($this);
    $phone = new Browser($this);
    $plain->login($this->email, SECRET);
    $phone->login($this->email, SECRET, remember: true);

    $this->tenant->run(fn () => CompanyUser::query()->where('user_id', $this->tenant->owner->getKey())->update(['status' => 'inactive', 'deactivated_at' => now()]));

    ($this->me)($plain)->assertUnauthorized()->assertJsonPath('code', 'session_revoked');
    ($this->me)($plain)->assertUnauthorized()->assertJsonPath('code', 'unauthenticated');

    $phone->idleTimePasses();
    ($this->me)($phone)->assertUnauthorized()->assertJsonPath('code', 'session_revoked');
    expect(RememberToken::query()->where('user_id', $this->tenant->owner->getKey())->count())->toBe(0);
    (new Browser($this))->login($this->email, SECRET)->assertStatus(422)->assertJsonPath('code', 'invalid_credentials');
});

test('the database caps a device token at 30 days from its issue', function (): void {
    $issued = CarbonImmutable::now();

    expect(fn () => RememberToken::query()->create([
        'user_id' => $this->tenant->owner->getKey(),
        'token_hash' => str_repeat('a', 64),
        'issued_at' => $issued,
        'expires_at' => $issued->addDays(31),
    ]))->toThrow(QueryException::class);
});

test('a user keeps at most 10 remembered devices', function (): void {
    config(['serviceflow.rate_limits.login_per_email_ip_per_minute' => 100, 'serviceflow.rate_limits.login_per_ip_per_minute' => 100]);
    foreach (range(1, 12) as $i) {
        (new Browser($this))->login($this->email, SECRET, remember: true)->assertOk();
    }

    expect(RememberToken::query()->where('user_id', $this->tenant->owner->getKey())->count())->toBe(10);
});

test('cookie attributes follow the scheme: HTTPS gets the __Host- prefix and Secure, HTTP the plain names', function (): void {
    $http = new Browser($this);
    $http->login($this->email, SECRET, remember: true);
    expect($http->cookieNames())->toContain('serviceflow_session', 'XSRF-TOKEN', 'serviceflow_remember')
        ->and($http->cookieNames())->not->toContain('__Host-serviceflow_session');

    $https = (new Browser($this))->withHeader('X-Forwarded-Proto', 'https');
    $response = $https->login($this->email, SECRET, remember: true);
    expect($https->cookieNames())->toContain('__Host-serviceflow_session', '__Host-serviceflow_remember', 'XSRF-TOKEN');

    foreach ($response->baseResponse->headers->getCookies() as $cookie) {
        expect($cookie->isSecure())->toBeTrue($cookie->getName())
            ->and($cookie->getSameSite())->toBe('lax');
        if ($cookie->getName() !== 'XSRF-TOKEN') {
            expect($cookie->isHttpOnly())->toBeTrue($cookie->getName())
                ->and($cookie->getPath())->toBe('/')
                ->and($cookie->getDomain())->toBeNull();
        }
    }
});

test('cookie modes: strict forces prefix and Secure, plain never uses the prefix', function (): void {
    config(['serviceflow.session.cookie_mode' => 'strict']);
    $strict = new Browser($this);
    $strict->login($this->email, SECRET);
    expect($strict->cookieNames())->toContain('__Host-serviceflow_session');

    config(['serviceflow.session.cookie_mode' => 'plain']);
    $plain = (new Browser($this))->withHeader('X-Forwarded-Proto', 'https');
    $response = $plain->login($this->email, SECRET);
    expect($plain->cookieNames())->toContain('serviceflow_session')->not->toContain('__Host-serviceflow_session');
    foreach ($response->baseResponse->headers->getCookies() as $cookie) {
        expect($cookie->isSecure())->toBeTrue($cookie->getName());
    }
});
