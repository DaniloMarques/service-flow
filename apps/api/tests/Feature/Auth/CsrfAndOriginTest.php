<?php

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Support\Browser;
use Tests\Support\ResetValkey;
use Tests\Support\Tenants;

// Proof (in process, real middleware and real CSRF): Sanctum SPA cookie flow with the Laravel 13 PreventRequestForgery.
// The proof through Nginx is in tests/Stack.

uses(DatabaseTransactions::class);

beforeEach(function (): void {
    ResetValkey::sessionsAndLimits();
    $this->tenant = Tenants::create('Empresa Csrf');
    $this->email = $this->tenant->owner->email;
    $this->browser = new Browser($this);
});

test('csrf-cookie answers 204 with the XSRF-TOKEN cookie readable by JavaScript and a session cookie', function (): void {
    $response = $this->browser->csrf();

    $response->assertStatus(204);
    $cookies = collect($response->baseResponse->headers->getCookies())->keyBy(fn ($c) => $c->getName());
    expect($cookies->keys()->all())->toContain('XSRF-TOKEN', 'serviceflow_session')
        ->and($cookies['XSRF-TOKEN']->isHttpOnly())->toBeFalse()
        ->and($cookies['serviceflow_session']->isHttpOnly())->toBeTrue()
        ->and($cookies['XSRF-TOKEN']->getSameSite())->toBe('lax');
});

test('a mutation without the token is 419, with the cookie value in X-XSRF-TOKEN it passes', function (): void {
    $this->browser->csrf();

    $this->browser->post('/api/v1/auth/login', ['email' => $this->email, 'password' => 'fictitious-password-123'], ['X-XSRF-TOKEN' => ''])
        ->assertStatus(419)->assertJsonPath('code', 'csrf_token_mismatch')->assertHeader('Content-Type', 'application/problem+json');

    $this->browser->post('/api/v1/auth/login', ['email' => $this->email, 'password' => 'fictitious-password-123'], ['X-XSRF-TOKEN' => 'garbage'])
        ->assertStatus(419);

    $this->browser->post('/api/v1/auth/login', ['email' => $this->email, 'password' => 'fictitious-password-123'])->assertOk();
});

test('public mutations need the token too (login, register, forgot, reset)', function (): void {
    foreach (['login', 'register-company', 'forgot-password', 'reset-password'] as $route) {
        (new Browser($this))->post("/api/v1/auth/$route", ['email' => 'a@example.test'])
            ->assertStatus(419);
    }
});

test('a token of another session is refused', function (): void {
    $other = new Browser($this);
    $other->csrf();
    $this->browser->csrf();

    $this->browser->post('/api/v1/auth/login', ['email' => $this->email, 'password' => 'fictitious-password-123'], ['X-XSRF-TOKEN' => rawurldecode($other->cookie('XSRF-TOKEN'))])
        ->assertStatus(419);
});

test('Laravel 13 Sec-Fetch-Site coexists with the token flow: same-origin passes alone, cross-site and same-site need the token', function (): void {
    $this->browser->csrf();
    $payload = ['email' => $this->email, 'password' => 'fictitious-password-123'];

    // A browser tells the truth in Sec-Fetch-Site (JavaScript cannot set it). Without a token:
    $this->browser->post('/api/v1/auth/login', $payload, ['X-XSRF-TOKEN' => '', 'Sec-Fetch-Site' => 'cross-site'])->assertStatus(419);
    $this->browser->post('/api/v1/auth/login', $payload, ['X-XSRF-TOKEN' => '', 'Sec-Fetch-Site' => 'same-site'])->assertStatus(419);
    $this->browser->post('/api/v1/auth/login', $payload, ['X-XSRF-TOKEN' => '', 'Sec-Fetch-Site' => 'none'])->assertStatus(419);
    $this->browser->post('/api/v1/auth/login', $payload, ['X-XSRF-TOKEN' => '', 'Sec-Fetch-Site' => 'same-origin'])->assertOk();
});

test('a foreign Origin or Referer is a 419 even with a valid token (Sanctum stateful domains)', function (): void {
    $this->browser->csrf();
    $payload = ['email' => $this->email, 'password' => 'fictitious-password-123'];

    $this->browser->post('/api/v1/auth/login', $payload, ['Origin' => 'https://evil.example'])->assertStatus(419);
    $this->browser->post('/api/v1/auth/login', $payload, ['Origin' => null, 'Referer' => 'https://evil.example/page'])->assertStatus(419);
    $this->browser->post('/api/v1/auth/login', $payload, ['Origin' => 'http://localhost:8088'])->assertOk();
});

test('reads never need the token, and a signed in session keeps working with it', function (): void {
    $this->browser->login($this->email, 'fictitious-password-123')->assertOk();

    $this->browser->get('/api/v1/auth/me')->assertOk();
    $this->browser->post('/api/v1/auth/session/keep-alive', [], ['X-XSRF-TOKEN' => ''])->assertStatus(419);
    $this->browser->post('/api/v1/auth/session/keep-alive')->assertOk();
});

test('login rotates the session id and the CSRF token (fixation), logout rotates them again', function (): void {
    $this->browser->csrf();
    $idBefore = $this->browser->sessionId();
    $tokenBefore = $this->browser->cookie('XSRF-TOKEN');

    $this->browser->post('/api/v1/auth/login', ['email' => $this->email, 'password' => 'fictitious-password-123'])->assertOk();
    $idAfter = $this->browser->sessionId();
    $tokenAfter = $this->browser->cookie('XSRF-TOKEN');

    expect($idAfter)->not->toBe($idBefore)->and($tokenAfter)->not->toBe($tokenBefore);

    $this->browser->post('/api/v1/auth/logout')->assertNoContent();
    expect($this->browser->sessionId())->not->toBe($idAfter)->and($this->browser->cookie('XSRF-TOKEN'))->not->toBe($tokenAfter);
});
