<?php

namespace App\Support\Queue;

use Closure;
use Throwable;

/**
 * For jobs that carry a secret in their payload (the invitation token). The payload is encrypted
 * at rest (ShouldBeEncrypted) and any failure is rethrown through guarded(): the exception text that lands in
 * failed_jobs and in the logs has the secrets replaced. Used as:
 *
 *     public function handle(): void { $this->guarded(fn () => $this->send()); }
 */
trait RedactsJobFailures
{
    /** @return list<string> values that must never appear in an exception message */
    abstract protected function secrets(): array;

    protected function guarded(Closure $work): mixed
    {
        try {
            return $work();
        } catch (Throwable $e) {
            throw new JobFailure($e::class, $this->redact($e->getMessage()));
        }
    }

    protected function redact(string $text): string
    {
        foreach (array_filter($this->secrets(), fn (string $secret): bool => $secret !== '') as $secret) {
            $text = str_replace([$secret, rawurlencode($secret), urlencode($secret)], '[redacted]', $text);
        }

        return $text;
    }
}
