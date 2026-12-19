<?php

namespace App\Support\Health;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Throwable;

/**
 * Checks what is needed to serve traffic and to process work: database, Valkey, and the heartbeat of the worker and
 * the scheduler (async-cache-files.md 6.4). A heartbeat key lives 3 minutes, so a stopped process shows up within
 * that time. The storage is not checked here.
 */
class ReadinessChecker
{
    public function __construct(private readonly Heartbeat $heartbeat) {}

    /**
     * @return array<string, bool> dependency name => healthy
     */
    public function check(): array
    {
        return [
            'database' => $this->attempt('database', function (): bool {
                DB::select('select 1');

                return true;
            }),
            'redis' => $this->attempt('redis', function (): bool {
                Redis::connection('default')->ping();

                return true;
            }),
            'worker' => $this->attempt('worker', fn (): bool => $this->heartbeat->isAlive(Heartbeat::WORKER)),
            'scheduler' => $this->attempt('scheduler', fn (): bool => $this->heartbeat->isAlive(Heartbeat::SCHEDULER)),
        ];
    }

    /**
     * @param  callable(): bool  $probe
     */
    private function attempt(string $name, callable $probe): bool
    {
        try {
            if ($probe()) {
                return true;
            }

            Log::error('Readiness check failed', ['dependency' => $name, 'reason' => 'heartbeat_missing']);

            return false;
        } catch (Throwable $e) {
            // Only the class is logged: messages may carry hosts or credentials.
            Log::error('Readiness check failed', ['dependency' => $name, 'exception' => $e::class]);

            return false;
        }
    }
}
