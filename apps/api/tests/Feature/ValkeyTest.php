<?php

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Redis;

beforeEach(function (): void {
    // Anything an earlier test of the run left in the cache database (the decoy hash of a failed login, for one)
    Redis::connection('cache')->flushdb();
});

afterEach(function (): void {
    Redis::connection('queue')->flushdb();
    Redis::connection('session')->flushdb();
    Redis::connection('limiter')->flushdb();
    Redis::connection('cache')->flushdb();
});

test('phpredis talks to Valkey', function (): void {
    expect(extension_loaded('redis'))->toBeTrue()
        ->and(config('database.redis.client'))->toBe('phpredis');

    $connection = Redis::connection('default');
    $info = $connection->info('server');

    expect($connection->client())->toBeInstanceOf(\Redis::class)
        ->and($connection->ping())->toBeTrue()
        ->and($info['server_name'] ?? null)->toBe('valkey');
});

test('SET and GET work with a TTL', function (): void {
    $connection = Redis::connection('default');

    $connection->setex('probe:ttl', 30, 'value');

    expect($connection->get('probe:ttl'))->toBe('value')
        ->and($connection->ttl('probe:ttl'))->toBeGreaterThan(0)->toBeLessThanOrEqual(30);

    Cache::put('probe:cache', 'cached', 1);
    expect(Cache::get('probe:cache'))->toBe('cached');

    sleep(2);
    expect(Cache::get('probe:cache'))->toBeNull();
});

test('Valkey runs with AOF on and noeviction', function (): void {
    $connection = Redis::connection('default');

    expect($connection->command('config', ['GET', 'appendonly']))->toBe(['appendonly' => 'yes'])
        ->and($connection->command('config', ['GET', 'maxmemory-policy']))->toBe(['maxmemory-policy' => 'noeviction']);
});

test('each role uses its own logical database', function (): void {
    $databases = collect(['default', 'cache', 'session', 'queue', 'limiter'])
        ->mapWithKeys(fn (string $name) => [$name => Redis::connection($name)->client()->getDbNum()]);

    expect($databases->all())->toBe(['default' => 10, 'cache' => 11, 'session' => 12, 'queue' => 13, 'limiter' => 14])
        ->and(config('cache.stores.redis.connection'))->toBe('cache')
        ->and(config('queue.connections.redis.connection'))->toBe('queue')
        ->and(config('session.connection'))->toBe('session')
        ->and(config('cache.limiter'))->toBe('limiter');
});

test('rate limiter counters go to the limiter database', function (): void {
    RateLimiter::hit('probe-probe', 60);

    expect((int) RateLimiter::attempts('probe-probe'))->toBe(1)
        ->and(Redis::connection('limiter')->dbsize())->toBeGreaterThan(0)
        ->and(Redis::connection('cache')->dbsize())->toBe(0);
});

test('flushing the cache does not delete queued jobs or sessions', function (): void {
    // Raw push on a queue no worker consumes, so the probe job is never processed.
    Queue::connection('redis')->pushRaw('{"displayName":"probe-probe"}', 'probe-test');
    Redis::connection('session')->set('probe:session', 'alive');
    Cache::put('probe:cached', 'x', 60);

    expect(Queue::connection('redis')->size('probe-test'))->toBe(1);

    Cache::flush();

    expect(Cache::get('probe:cached'))->toBeNull()
        ->and(Redis::connection('cache')->dbsize())->toBe(0)
        ->and(Queue::connection('redis')->size('probe-test'))->toBe(1)
        ->and(Redis::connection('session')->get('probe:session'))->toBe('alive');
});
