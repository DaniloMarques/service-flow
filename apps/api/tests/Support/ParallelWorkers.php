<?php

namespace Tests\Support;

use RuntimeException;

/**
 * Starts real PHP processes (each with its own database connection) and collects their JSON output.
 */
final class ParallelWorkers
{
    /**
     * @param  list<list<array<string, mixed>>>  $tasksPerProcess  tasks run in sequence by each process
     * @param  string|null  $script  the child process script (the order creations by default)
     * @return list<array<string, mixed>>
     */
    public static function run(array $tasksPerProcess, float $bootSeconds = 4.0, ?string $script = null): array
    {
        $startAt = microtime(true) + $bootSeconds;
        $env = array_merge(getenv(), ['APP_ENV' => 'testing']);
        $script ??= __DIR__.'/concurrency-worker.php';

        $processes = [];
        foreach ($tasksPerProcess as $tasks) {
            $json = json_encode(['start_at' => $startAt, 'tasks' => $tasks], JSON_THROW_ON_ERROR);
            $process = proc_open([PHP_BINARY, $script, $json], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
            if (! is_resource($process)) {
                throw new RuntimeException('Could not start a worker process.');
            }
            $processes[] = [$process, $pipes];
        }

        $lines = [];
        foreach ($processes as [$process, $pipes]) {
            $stdout = (string) stream_get_contents($pipes[1]);
            $stderr = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $code = proc_close($process);

            if ($code !== 0) {
                throw new RuntimeException("Worker failed ($code): $stderr $stdout");
            }

            foreach (array_filter(explode("\n", $stdout)) as $line) {
                $lines[] = json_decode($line, true, flags: JSON_THROW_ON_ERROR);
            }
        }

        return $lines;
    }
}
