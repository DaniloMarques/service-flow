<?php

namespace Tests\Support\Jobs;

use App\Support\Queue\QueueProfile;
use App\Support\Queue\UsesQueueProfile;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Redis;

/**
 * A job of one of the four job queues that records, in Valkey, in which order and how many times a real worker ran
 * it. With $failTimes it fails that many times first, to exercise retries; backoff is short and jittered.
 */
class RecordingJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, UsesQueueProfile;

    public function __construct(public readonly string $queueName, public readonly string $label, public readonly int $failTimes = 0, public readonly int $maxTries = 3)
    {
        $this->applyQueueProfile();
        $this->tries = $maxTries;
    }

    public function handle(): void
    {
        $redis = Redis::connection('default');
        $attempt = $redis->incr('probe:attempts:'.$this->label);
        $redis->rpush('probe:order', $this->label.'@'.$this->queueName);
        $redis->rpush('probe:times:'.$this->label, (string) microtime(true));

        if ($attempt <= $this->failTimes) {
            throw new \RuntimeException('planned failure '.$attempt);
        }

        $redis->set('probe:done:'.$this->label, '1');
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return QueueProfile::jitter([1, 2]);
    }

    protected function profileQueue(): string
    {
        return $this->queueName;
    }
}
