<?php

namespace Tests\Support;

use Illuminate\Support\Facades\Redis;

/** The tests own logical databases 10 to 14 of Valkey; this empties the ones a test may have dirtied. */
final class ResetValkey
{
    public static function sessionsAndLimits(): void
    {
        Redis::connection('session')->flushdb();
        Redis::connection('limiter')->flushdb();
    }

    public static function all(): void
    {
        foreach (['default', 'cache', 'session', 'queue', 'limiter'] as $connection) {
            Redis::connection($connection)->flushdb();
        }
    }
}
