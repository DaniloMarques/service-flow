<?php

use Tests\Stack\Stack;
use Tests\Stack\StackClient;

// the internal listener of the proxy (8081) is for the Next.js server only. These tests call it from the host, which
// reaches a container through the gateway of the Compose network (172.30.123.1): that address is refused, whatever the
// route. The positive side (the web container gets GET /auth/me, everything else 404 or 403) is `make check-internal-listener`.

pest()->group('auth');

beforeEach(fn () => Stack::resetLimiter());
afterEach(fn () => Stack::resetLimiter());

function internal(): StackClient
{
    $url = (string) getenv('STACK_INTERNAL_URL');
    if ($url === '') {
        throw new RuntimeException('STACK_INTERNAL_URL is not set (make verify-auth sets it).');
    }

    return new StackClient($url);
}

test('the host side of the bridge is refused on the internal listener, on /auth/me and on every other route', function (): void {
    $client = internal();
    $headers = ['X-Forwarded-Proto' => 'https', 'X-Forwarded-Host' => 'localhost:8443'];

    foreach (['/api/v1/auth/me', '/api/v1/auth/login', '/sanctum/csrf-cookie', '/api/health/ready', '/'] as $path) {
        expect($client->get($path, $headers)->status)->toBe(403, "GET $path");
    }
});

test('ten wrong logins with a different forged X-Forwarded-For each cannot be counted or used to dodge the 429', function (): void {
    $client = internal();

    $statuses = [];
    foreach (range(1, 10) as $i) {
        $statuses[] = $client->request('POST', '/api/v1/auth/login', ['email' => 'bypass.probe@example.test', 'password' => 'whatever password 12'], [
            'X-Forwarded-For' => "198.51.100.$i", 'X-Forwarded-Proto' => 'https', 'X-Forwarded-Host' => 'localhost:8443',
        ])->status;
    }

    // Before the fix these were ten 422 and ten counters login:ip:198.51.100.1..10 in Valkey
    expect(array_unique($statuses))->toBe([403]);
    $forged = array_filter(Stack::valkey(Stack::limiterDb())->keys('*login:ip:198.51.100.*'));
    expect($forged)->toBe([]);

    // and the public edge still limits the same e-mail by the real address
    $public = Stack::client('http');
    $public->csrf();
    $codes = [];
    foreach (range(1, 8) as $i) {
        $codes[] = $public->post('/api/v1/auth/login', ['email' => 'bypass.probe@example.test', 'password' => 'whatever password 12'])->status;
    }
    expect($codes)->toContain(429);
});
