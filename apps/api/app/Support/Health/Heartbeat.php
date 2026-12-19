<?php

namespace App\Support\Health;

use Illuminate\Support\Facades\Redis;

/**
 * Liveness marks of the scheduler and the worker (async-cache-files.md 6.4, NFR-REL-06). The scheduler writes its
 * own mark every minute and dispatches a job that writes the worker mark when a worker consumes it. Each key
 * lives for 3 minutes, so a mark older than that is gone and the readiness check fails.
 */
final class Heartbeat
{
    public const SCHEDULER = 'heartbeat:scheduler';

    public const WORKER = 'heartbeat:worker';

    public function beat(string $component): void
    {
        Redis::connection('default')->setex($component, (int) config('serviceflow.heartbeat.ttl_seconds'), (string) now()->getTimestamp());
    }

    public function isAlive(string $component): bool
    {
        return (bool) Redis::connection('default')->exists($component);
    }

    public function lastBeat(string $component): ?int
    {
        $value = Redis::connection('default')->get($component);

        return is_numeric($value) ? (int) $value : null;
    }
}
