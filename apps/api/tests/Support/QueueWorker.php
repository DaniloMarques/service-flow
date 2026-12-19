<?php

namespace Tests\Support;

use RuntimeException;

/**
 * A real `php artisan queue:work` process (its own PHP, its own connections), started and stopped by a test.
 */
final class QueueWorker
{
    /** @var resource|null */
    private $process = null;

    /** @var array<int, resource> */
    private array $pipes = [];

    /** @param  array<string, string>  $env */
    public function __construct(private readonly array $env = []) {}

    public function start(bool $stopWhenEmpty = false, string $queues = 'notifications,files,default,maintenance'): self
    {
        $command = [PHP_BINARY, base_path('artisan'), 'queue:work', 'redis', "--queue=$queues", '--sleep=1', '--max-time=60'];
        if ($stopWhenEmpty) {
            $command[] = '--stop-when-empty';
        }

        $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $this->pipes, base_path(), [...getenv(), 'APP_ENV' => 'testing', ...$this->env]);
        if (! is_resource($process)) {
            throw new RuntimeException('Could not start the queue worker.');
        }
        $this->process = $process;
        stream_set_blocking($this->pipes[1], false);
        stream_set_blocking($this->pipes[2], false);

        return $this;
    }

    /** Waits until the condition is true or the time is up. */
    public function waitUntil(callable $condition, float $seconds = 20.0): bool
    {
        $deadline = microtime(true) + $seconds;
        while (microtime(true) < $deadline) {
            if ($condition()) {
                return true;
            }
            usleep(100_000);
        }

        return (bool) $condition();
    }

    /** Waits for a `--stop-when-empty` worker to exit; returns its output. */
    public function finish(float $seconds = 30.0): string
    {
        $deadline = microtime(true) + $seconds;
        while ($this->process !== null && microtime(true) < $deadline) {
            $status = proc_get_status($this->process);
            if (! $status['running']) {
                break;
            }
            usleep(100_000);
        }

        return $this->stop();
    }

    /** SIGTERM (the worker finishes its job and exits), then collects stdout and stderr. */
    public function stop(): string
    {
        if ($this->process === null) {
            return '';
        }

        $output = (string) stream_get_contents($this->pipes[1]).(string) stream_get_contents($this->pipes[2]);
        $status = proc_get_status($this->process);
        if ($status['running']) {
            proc_terminate($this->process, 15);
            usleep(300_000);
            $output .= (string) stream_get_contents($this->pipes[1]).(string) stream_get_contents($this->pipes[2]);
        }
        foreach ($this->pipes as $pipe) {
            fclose($pipe);
        }
        proc_close($this->process);
        $this->process = null;

        return $output;
    }

    public function __destruct()
    {
        $this->stop();
    }
}
