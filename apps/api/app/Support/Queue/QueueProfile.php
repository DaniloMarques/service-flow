<?php

namespace App\Support\Queue;

use InvalidArgumentException;

/**
 * Retry profile of each of the four queues (async-cache-files.md 1.1): attempts, timeout and backoff.
 * The values live in config/serviceflow.php. Backoff delays get a random jitter so that failures of many jobs
 * at the same moment do not retry in lockstep (BR-NOT-06).
 */
final class QueueProfile
{
    /** @return list<string> queue names in worker consumption order */
    public static function queues(): array
    {
        /** @var list<string> */
        return config('serviceflow.queues.order');
    }

    public static function tries(string $queue): int
    {
        return (int) self::profile($queue)['tries'];
    }

    public static function timeout(string $queue): int
    {
        return (int) self::profile($queue)['timeout'];
    }

    /** @return list<int> base delays in seconds, without jitter */
    public static function baseBackoff(string $queue): array
    {
        /** @var list<int> */
        return self::profile($queue)['backoff'];
    }

    /**
     * Delays of one queue with jitter: each base delay varies by up to +-20% (config), never below one second.
     *
     * @return list<int>
     */
    public static function backoff(string $queue): array
    {
        return self::jitter(self::baseBackoff($queue));
    }

    /**
     * @param  list<int>  $delays  seconds
     * @return list<int>
     */
    public static function jitter(array $delays): array
    {
        $fraction = (float) config('serviceflow.queues.jitter');

        return array_map(
            fn (int $delay): int => max(1, (int) round($delay * (1 + (random_int(-1000, 1000) / 1000) * $fraction))),
            $delays,
        );
    }

    /** The longest job timeout: retry_after of the Redis queue must be larger. */
    public static function longestTimeout(): int
    {
        return max(array_map(fn (string $queue): int => self::timeout($queue), self::queues()));
    }

    /** @return array{tries: int, timeout: int, backoff: list<int>} */
    private static function profile(string $queue): array
    {
        /** @var array{tries: int, timeout: int, backoff: list<int>}|null $profile */
        $profile = config('serviceflow.queues.profiles.'.$queue);

        return $profile ?? throw new InvalidArgumentException("Unknown queue [$queue].");
    }
}
