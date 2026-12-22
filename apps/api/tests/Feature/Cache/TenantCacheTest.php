<?php

use App\Modules\Tenancy\Exceptions\NoTenantContext;
use App\Modules\Tenancy\TenantCache;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;
use Tests\Support\Cleanup;
use Tests\Support\Tenants;

// ARQ-06 at runtime (multi-tenancy.md 6, ISO-50 to ISO-52 base): keys carry the tenant, never leak, invalidate per company.

beforeEach(function (): void {
    Cleanup::all();
    Redis::connection('cache')->flushdb();
    $this->a = Tenants::create('Empresa A');
    $this->b = Tenants::create('Empresa B');
});

afterEach(function (): void {
    Redis::connection('cache')->flushdb();
    Cleanup::all();
});

function inTenant(object $tenant, Closure $callback): mixed
{
    return app(TenantContext::class)->run($tenant->id(), fn () => $callback(app(TenantCache::class)));
}

test('every key starts with t:{company_id}: and the store holds exactly that key', function (): void {
    $key = inTenant($this->a, function (TenantCache $cache): string {
        $cache->put('dash:all:abc', ['open' => 3], 60);

        return $cache->keyFor('dash:all:abc');
    });

    expect($key)->toStartWith('t:'.$this->a->id().':')
        ->and(Cache::get($key))->toBe(['open' => 3]);
});

test('company B never reads what company A cached under the same key', function (): void {
    inTenant($this->a, fn (TenantCache $cache) => $cache->put('dash:all', 'values of A', 60));

    expect(inTenant($this->b, fn (TenantCache $cache) => $cache->get('dash:all')))->toBeNull();

    inTenant($this->b, fn (TenantCache $cache) => $cache->put('dash:all', 'values of B', 60));

    expect(inTenant($this->a, fn (TenantCache $cache) => $cache->get('dash:all')))->toBe('values of A')
        ->and(inTenant($this->b, fn (TenantCache $cache) => $cache->get('dash:all')))->toBe('values of B');
});

test('without a tenant context nothing is read or written (no shared fallback key)', function (): void {
    $cache = app(TenantCache::class);

    expect(fn () => $cache->get('dash:all'))->toThrow(NoTenantContext::class)
        ->and(fn () => $cache->put('dash:all', 1, 60))->toThrow(NoTenantContext::class)
        ->and(fn () => $cache->invalidate())->toThrow(NoTenantContext::class);
});

test('invalidate drops every entry of one company and leaves the other company alone', function (): void {
    foreach ([$this->a, $this->b] as $tenant) {
        inTenant($tenant, function (TenantCache $cache): void {
            $cache->put('one', 'v1', 60);
            $cache->put('two', 'v2', 60);
        });
    }

    inTenant($this->a, fn (TenantCache $cache) => $cache->invalidate());

    expect(inTenant($this->a, fn (TenantCache $cache) => [$cache->get('one'), $cache->get('two')]))->toBe([null, null])
        ->and(inTenant($this->b, fn (TenantCache $cache) => [$cache->get('one'), $cache->get('two')]))->toBe(['v1', 'v2']);

    // The company can cache again after the invalidation.
    inTenant($this->a, fn (TenantCache $cache) => $cache->put('one', 'again', 60));
    expect(inTenant($this->a, fn (TenantCache $cache) => $cache->get('one')))->toBe('again');
});

test('remember computes once, forget removes one key, a TTL is mandatory and entries expire', function (): void {
    $calls = 0;

    inTenant($this->a, function (TenantCache $cache) use (&$calls): void {
        $compute = function () use (&$calls): string {
            $calls++;

            return 'value';
        };

        expect($cache->remember('k', 60, $compute))->toBe('value')
            ->and($cache->remember('k', 60, $compute))->toBe('value');

        $cache->forget('k');
        expect($cache->get('k'))->toBeNull();

        expect(fn () => $cache->put('k', 1, 0))->toThrow(InvalidArgumentException::class, 'TTL');

        $cache->put('short', 1, 1);
    });

    expect($calls)->toBe(1);

    sleep(2);
    expect(inTenant($this->a, fn (TenantCache $cache) => $cache->get('short')))->toBeNull();
});

test('a key with characters outside the safe set is refused (no prefix escape)', function (): void {
    inTenant($this->a, function (TenantCache $cache): void {
        foreach (['', 'has space', "new\nline", 'a/b', str_repeat('x', 151), 't:'.$this->b->id().':g0:one{x}'] as $key) {
            expect(fn () => $cache->get($key))->toThrow(InvalidArgumentException::class);
        }
    });
});

test('global keys are a closed list under g:, usable without a tenant', function (): void {
    $cache = app(TenantCache::class);

    $cache->putGlobalForever(TenantCache::GLOBAL_DECOY_HASH, 'hash');

    expect($cache->getGlobal(TenantCache::GLOBAL_DECOY_HASH))->toBe('hash')
        ->and(Cache::get('g:'.TenantCache::GLOBAL_DECOY_HASH))->toBe('hash')
        ->and(fn () => $cache->getGlobal('anything-else'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => $cache->putGlobalForever('dash', 1))->toThrow(InvalidArgumentException::class);
});
