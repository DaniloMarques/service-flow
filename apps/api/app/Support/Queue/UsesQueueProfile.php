<?php

namespace App\Support\Queue;

/**
 * Gives a job the queue, attempts, timeout and jittered backoff of its job profile. The job calls
 * applyQueueProfile() in its constructor and names its queue in profileQueue().
 */
trait UsesQueueProfile
{
    public int $tries = 1;

    public int $timeout = 60;

    protected function applyQueueProfile(): void
    {
        $queue = $this->profileQueue();

        $this->onQueue($queue);
        $this->tries = QueueProfile::tries($queue);
        $this->timeout = QueueProfile::timeout($queue);
    }

    /** @return list<int> seconds before each retry (jittered) */
    public function backoff(): array
    {
        return QueueProfile::backoff($this->profileQueue());
    }

    abstract protected function profileQueue(): string;
}
