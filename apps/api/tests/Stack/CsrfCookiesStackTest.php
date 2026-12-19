<?php

use Tests\Stack\Stack;

// Proof against the running stack: real HTTP through Nginx on 8088 (HTTP) and 8443 (HTTPS, self signed), PHP-FPM,
// Valkey sessions. Run by `make verify-auth`. Seeded users: owner.a and owner.b (make seed).

pest()->group('auth');

dataset('schemes', fn () => array_keys(Stack::urls()));

beforeEach(fn () => Stack::resetLimiter());
afterEach(fn () => Stack::resetLimiter());

const SEED_PASSWORD_ENV = 'SEED_USER_PASSWORD';

function seedPassword(): string
{
    return (string) getenv(SEED_PASSWORD_ENV);
}

test('csrf-cookie behind Nginx: 204, XSRF-TOKEN readable, session cookie with the attributes of the scheme', function (string $scheme): void {
    $client = Stack::client($scheme);

    $response = $client->csrf();

    expect($response->status)->toBe(204)
        ->and($response->header('X-Request-Id'))->not->toBeNull()
        ->and($response->setCookie('XSRF-TOKEN'))->not->toBeNull()
        ->and($response->setCookie('XSRF-TOKEN'))->not->toContain('HttpOnly');

    if ($scheme === 'https') {
        $session = $response->setCookie('__Host-serviceflow_session');
        expect($session)->not->toBeNull()
            ->and($session)->toContain('; secure')->toContain('; httponly')->toContain('samesite=lax')->toContain('path=/')
            ->and(strtolower((string) $session))->not->toContain('domain=')
            ->and($response->setCookie('XSRF-TOKEN'))->toContain('; secure')
            ->and($client->cookieNames())->toContain('__Host-serviceflow_session')
            ->and($client->rejectedCookies)->toBe([]);
    } else {
        $session = $response->setCookie('serviceflow_session');
        expect($session)->not->toBeNull()
            ->and($session)->toContain('httponly')->toContain('samesite=lax')->not->toContain('secure')
            ->and($response->setCookie('__Host-serviceflow_session'))->toBeNull();
    }
})->with('schemes');

test('login and /auth/me with the X-XSRF-TOKEN flow, 419 without the token', function (string $scheme): void {
    $client = Stack::client($scheme);
    $client->csrf();

    $withoutToken = $client->request('POST', '/api/v1/auth/login', ['email' => 'owner.a@example.test', 'password' => seedPassword()], ['X-XSRF-TOKEN' => '']);
    expect($withoutToken->status)->toBe(419)
        ->and($withoutToken->code())->toBe('csrf_token_mismatch')
        ->and($withoutToken->header('Content-Type'))->toContain('application/problem+json')
        ->and($withoutToken->json()['request_id'])->toBe($withoutToken->header('X-Request-Id'));

    $login = $client->post('/api/v1/auth/login', ['email' => 'owner.a@example.test', 'password' => seedPassword()]);
    expect($login->status)->toBe(200)
        ->and($login->json()['data']['membership']['role_key'])->toBe('owner')
        ->and($login->header('Cache-Control'))->toContain('no-store')
        ->and($login->header('X-Session-Idle-Expires-At'))->not->toBeNull()
        ->and($login->header('X-Session-Absolute-Expires-At'))->not->toBeNull()
        ->and($client->rejectedCookies)->toBe([]);

    $me = $client->get('/api/v1/auth/me');
    expect($me->status)->toBe(200)->and($me->json()['data']['user']['email'])->toBe('owner.a@example.test');

    // A mutation with the cookie session but no token is 419, with a token it passes
    expect($client->request('POST', '/api/v1/auth/session/keep-alive', [], ['X-XSRF-TOKEN' => ''])->status)->toBe(419)
        ->and($client->post('/api/v1/auth/session/keep-alive')->status)->toBe(200);
})->with('schemes');

test('__Host- prefix: accepted by a browser jar over HTTPS, and the HTTP fallback never sends it', function (): void {
    $https = Stack::client('https');
    $login = $https->login('owner.a@example.test', seedPassword());

    expect($login->status)->toBe(200)
        ->and($https->cookieNames())->toContain('__Host-serviceflow_session')
        ->and($https->rejectedCookies)->toBe([])
        ->and($https->get('/api/v1/auth/me')->status)->toBe(200);

    // A jar that applies the prefix rules would refuse the same cookie over plain HTTP: the server does not send it there.
    $http = Stack::client('http');
    $http->login('owner.a@example.test', seedPassword());
    expect($http->cookieNames())->toContain('serviceflow_session')->not->toContain('__Host-serviceflow_session')
        ->and($http->rejectedCookies)->toBe([])
        ->and($http->get('/api/v1/auth/me')->status)->toBe(200);
})->skip(fn () => ! isset(Stack::urls()['https']), 'HTTPS is not enabled (make certs)');

test('401 after the session expires: session_expired once, then unauthenticated', function (string $scheme): void {
    $client = Stack::client($scheme);
    $client->login('owner.a@example.test', seedPassword());
    expect($client->get('/api/v1/auth/me')->status)->toBe(200);

    Stack::expireSession($client);

    $expired = $client->get('/api/v1/auth/me');
    expect($expired->status)->toBe(401)->and($expired->code())->toBe('session_expired');
    expect($client->get('/api/v1/auth/me')->code())->toBe('unauthenticated');
})->with('schemes');

test('429 comes before 419: a flood of login attempts without any CSRF token', function (string $scheme): void {
    $client = Stack::client($scheme);
    $client->csrf();

    $statuses = [];
    foreach (range(1, 8) as $i) {
        $statuses[] = $client->request('POST', '/api/v1/auth/login', ['email' => 'flood@example.test', 'password' => 'whatever password 12'], ['X-XSRF-TOKEN' => ''])->status;
    }
    $limited = $client->request('POST', '/api/v1/auth/login', ['email' => 'flood@example.test', 'password' => 'whatever password 12'], ['X-XSRF-TOKEN' => '']);

    // The first attempts are 419 (no token), then the limiter (5 per minute per e-mail and IP) answers first
    expect($statuses)->toContain(419)->toContain(429)
        ->and($limited->status)->toBe(429)
        ->and($limited->code())->toBe('rate_limited')
        ->and((int) $limited->header('Retry-After'))->toBeGreaterThan(0)
        ->and($limited->json()['retry_after_seconds'])->toBe((int) $limited->header('Retry-After'));
    // 429 is the first answer once the quota is gone, whatever else is wrong with the request
    expect(array_search(429, $statuses, true))->toBeGreaterThan(0);
})->with('schemes');

test('precedence on real routes: 429, 419, 401, 404, 422', function (string $scheme): void {
    $client = Stack::client($scheme);
    $client->csrf();

    // 419 over 401 and 422: a mutation of a protected route, no token, no session, invalid body
    $r419 = $client->request('PATCH', '/api/v1/auth/me', ['name' => 'x'], ['X-XSRF-TOKEN' => '']);
    // 401 over 422: token ok, no session, invalid body
    $r401 = $client->request('PATCH', '/api/v1/auth/me', ['name' => 'x']);
    // 404: a route that does not exist
    $r404 = $client->get('/api/v1/auth/nothing');
    // 422: token ok, public route, invalid body
    $r422 = $client->post('/api/v1/auth/login', ['email' => 'not-an-email', 'password' => 'x']);

    expect([$r419->status, $r401->status, $r404->status, $r422->status])->toBe([419, 401, 404, 422])
        ->and($r401->code())->toBe('unauthenticated')
        ->and($r404->code())->toBe('not_found')
        ->and($r422->json()['errors']['email'][0]['code'])->toBe('email_invalid');

    // 429 first: use up the per IP limit of the anonymous group and see it win over a missing token
    foreach (range(1, 8) as $i) {
        $client->request('POST', '/api/v1/auth/login', ['email' => 'precedence@example.test', 'password' => 'whatever password 12']);
    }
    expect($client->request('POST', '/api/v1/auth/login', ['email' => 'precedence@example.test', 'password' => 'whatever password 12'], ['X-XSRF-TOKEN' => ''])->status)->toBe(429);
    // The 403, 409 and the 404/403 order need resource routes that arrive in the MVP: covered in process by PrecedenceTest
})->with('schemes');

test('PreventRequestForgery of Laravel 13 (Sec-Fetch-Site) coexists with the Sanctum token flow', function (string $scheme): void {
    $client = Stack::client($scheme);
    $client->csrf();
    $body = ['email' => 'owner.a@example.test', 'password' => seedPassword()];

    // Browsers send Sec-Fetch-Site themselves; the token is not needed for a same-origin request, and is for all others
    foreach (['cross-site', 'same-site', 'none'] as $site) {
        expect($client->request('POST', '/api/v1/auth/login', $body, ['X-XSRF-TOKEN' => '', 'Sec-Fetch-Site' => $site])->status)->toBe(419, $site);
    }
    // (the limiter counts every attempt, so start each group of attempts from an empty counter)
    Stack::resetLimiter();
    expect($client->request('POST', '/api/v1/auth/login', $body, ['X-XSRF-TOKEN' => '', 'Sec-Fetch-Site' => 'same-origin'])->status)->toBe(200);

    // And the plain token flow still works with the header present
    Stack::resetLimiter();
    $other = Stack::client($scheme);
    $other->csrf();
    expect($other->request('POST', '/api/v1/auth/login', $body, ['Sec-Fetch-Site' => 'same-origin'])->status)->toBe(200);

    // A foreign Origin is refused even with a valid token (Sanctum stateful domains)
    Stack::resetLimiter();
    $foreign = Stack::client($scheme);
    $foreign->csrf();
    expect($foreign->request('POST', '/api/v1/auth/login', $body, ['Origin' => 'https://evil.example'])->status)->toBe(419);
})->with('schemes');

test('trusted proxy: the limits count the real peer address, not a forged X-Forwarded-For', function (string $scheme): void {
    $client = Stack::client($scheme);
    $client->csrf();

    $client->post('/api/v1/auth/login', ['email' => 'ip.probe@example.test', 'password' => 'whatever password 12'], ['X-Forwarded-For' => '203.0.113.250']);

    $keys = array_values(array_filter(Stack::valkey(Stack::limiterDb())->keys('*login:ip:*'), fn (string $key): bool => ! str_ends_with($key, ':timer')));
    $ips = array_map(fn (string $key): string => substr($key, strrpos($key, 'login:ip:') + 9), $keys);

    // exactly one counter, for an address that is not the forged one (nginx replaces the header with $remote_addr)
    expect($ips)->toHaveCount(1)
        ->and($ips[0])->not->toBe('203.0.113.250')
        ->and(filter_var($ips[0], FILTER_VALIDATE_IP))->not->toBeFalse();
    fwrite(STDERR, "\n[stack] limiter counted IP {$ips[0]} over $scheme (the client sent X-Forwarded-For: 203.0.113.250)\n");
})->with('schemes');

test('the content negotiation of errors: problem+json with request id for the common cases', function (string $scheme): void {
    $client = Stack::client($scheme);

    $notFound = $client->get('/api/v1/nothing-here');
    $badMethod = $client->get('/api/v1/auth/login');
    $unsupported = $client->request('POST', '/api/v1/auth/login', null, ['Content-Type' => 'text/plain']);

    foreach ([$notFound, $badMethod] as $response) {
        expect($response->header('Content-Type'))->toContain('application/problem+json')
            ->and($response->json()['request_id'])->toBe($response->header('X-Request-Id'));
    }
    expect($notFound->status)->toBe(404)->and($badMethod->status)->toBe(405)->and($badMethod->header('Allow'))->toContain('POST')
        ->and($unsupported->status)->toBeIn([419, 415]);
})->with('schemes');
