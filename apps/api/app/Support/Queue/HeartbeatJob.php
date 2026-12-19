<?php

namespace App\Support\Queue;

use App\Support\Health\Heartbeat;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

/**
 * Dispatched every minute by the scheduler on the `default` queue: when a worker runs it, the worker mark is
 * written. A "no tenant" job (closed list of ARQ-07): it touches no table.
 */
class HeartbeatJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, UsesQueueProfile;

    public function __construct()
    {
        $this->applyQueueProfile();
    }

    public function handle(Heartbeat $heartbeat): void
    {
        $heartbeat->beat(Heartbeat::WORKER);
    }

    protected function profileQueue(): string
    {
        return 'default';
    }
}
