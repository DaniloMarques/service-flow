<?php

use App\Support\Health\Heartbeat;
use Illuminate\Support\Facades\Config;

test('live returns 200 with a request id', function (): void {
    $response = $this->getJson('/api/health/live');

    $response->assertOk()
        ->assertExactJson(['data' => ['status' => 'ok']])
        ->assertHeader('X-Request-Id')
        ->assertHeader('Cache-Control', 'no-store, private');
});

test('ready returns 200 when database, valkey, worker and scheduler are alive', function (): void {
    $heartbeat = app(Heartbeat::class);
    $heartbeat->beat(Heartbeat::WORKER);
    $heartbeat->beat(Heartbeat::SCHEDULER);

    $this->getJson('/api/health/ready')
        ->assertOk()
        ->assertExactJson(['data' => ['status' => 'ok', 'checks' => ['database' => 'ok', 'redis' => 'ok', 'worker' => 'ok', 'scheduler' => 'ok']]]);
});

test('live stays 200 and ready returns a 503 problem when dependencies are down', function (): void {
    // Nothing listens on port 1: both dependencies fail fast and for real.
    Config::set('database.connections.pgsql.host', '127.0.0.1');
    Config::set('database.connections.pgsql.port', '1');
    Config::set('database.redis.default.host', '127.0.0.1');
    Config::set('database.redis.default.port', '1');

    $this->getJson('/api/health/live')->assertOk();

    $response = $this->getJson('/api/health/ready', ['X-Request-Id' => 'req-down-1']);

    $response->assertStatus(503)
        ->assertHeader('Content-Type', 'application/problem+json')
        ->assertHeader('X-Request-Id', 'req-down-1')
        ->assertJson([
            'type' => 'urn:serviceflow:problem:service_unavailable',
            'status' => 503,
            'code' => 'service_unavailable',
            'instance' => '/api/health/ready',
            'request_id' => 'req-down-1',
        ]);

    // No hosts, ports or driver messages leak to the public body.
    expect($response->getContent())->not->toContain('127.0.0.1')->not->toContain('SQLSTATE');
});
