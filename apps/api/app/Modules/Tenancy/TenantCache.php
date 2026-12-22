<?php

namespace App\Modules\Tenancy;

use Closure;
use Illuminate\Contracts\Cache\Repository;
use InvalidArgumentException;

/**
 * The only door to the application cache (ADR-0014 item 4, ADR-0004 item 4, multi-tenancy.md 6, BR-TEN-09).
 *
 * Every key is built here as `t:{company_id}:g{generation}:{key}` from the TenantContext, so no caller can read or write
 * another company's entry, and a missing context fails instead of falling back to a shared key. Invalidating a company
 * raises its generation: the old entries become unreachable at once and expire by their own TTL. A key without a TTL
 * does not exist (async-cache-files.md 3: cache only with a TTL and a documented invalidation).
 *
 * Keys that really belong to no tenant start with `g:` and are a closed list (GLOBAL_KEYS). Never cache a CPF, a CNPJ,
 * a presigned URL or an authorization answer (async-cache-files.md 3.2).
 */
final class TenantCache
{
    /** Global keys, by name. Adding one is a reviewed change, the architecture test lists the callers. */
    public const GLOBAL_DECOY_HASH = 'auth:decoy-hash';

    private const GLOBAL_KEYS = [self::GLOBAL_DECOY_HASH];

    public function __construct(
        private readonly Repository $cache,
        private readonly TenantContext $tenant,
    ) {}

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->cache->get($this->key($key), $default);
    }

    public function put(string $key, mixed $value, int $ttlSeconds): void
    {
        $this->assertTtl($ttlSeconds);
        $this->cache->put($this->key($key), $value, $ttlSeconds);
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    public function remember(string $key, int $ttlSeconds, Closure $callback): mixed
    {
        $this->assertTtl($ttlSeconds);

        return $this->cache->remember($this->key($key), $ttlSeconds, $callback);
    }

    public function forget(string $key): void
    {
        $this->cache->forget($this->key($key));
    }

    /** Drops every entry of the current company at once (for example after the role matrix or the data of a dashboard changes). */
    public function invalidate(): void
    {
        $this->cache->increment($this->generationKey());
    }

    /** The full key an entry of the current company has in the store (for tests and for log lines, never for clients). */
    public function keyFor(string $key): string
    {
        return $this->key($key);
    }

    public function getGlobal(string $name): mixed
    {
        return $this->cache->get($this->globalKey($name));
    }

    public function putGlobalForever(string $name, mixed $value): void
    {
        $this->cache->forever($this->globalKey($name), $value);
    }

    private function key(string $key): string
    {
        if (preg_match('/^[A-Za-z0-9:_.-]{1,150}$/', $key) !== 1) {
            throw new InvalidArgumentException('A cache key is 1 to 150 characters of letters, digits and : _ . -');
        }

        $generation = (int) $this->cache->get($this->generationKey(), 0);

        return 't:'.$this->tenant->id().':g'.$generation.':'.$key;
    }

    private function generationKey(): string
    {
        return 't:'.$this->tenant->id().':gen';
    }

    private function globalKey(string $name): string
    {
        if (! in_array($name, self::GLOBAL_KEYS, true)) {
            throw new InvalidArgumentException("[$name] is not a registered global cache key.");
        }

        return 'g:'.$name;
    }

    private function assertTtl(int $ttlSeconds): void
    {
        if ($ttlSeconds < 1) {
            throw new InvalidArgumentException('A cache entry needs a TTL of at least one second.');
        }
    }
}
