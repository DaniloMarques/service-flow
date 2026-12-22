<?php

namespace App\Modules\Identity\Http\Middleware;

use App\Modules\Identity\Auth\AuthEvents;
use App\Modules\Tenancy\TenantContext;
use App\Support\Http\Problem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Evaluates named limiters (Support/RateLimits). Every limit is checked first and only then counted, so a
 * rejected request does not consume the quota. A rejection is a 429 problem with Retry-After (BR-SEC-02).
 */
final class RateLimitGate
{
    public function __construct(private readonly AuthEvents $events, private readonly TenantContext $tenant) {}

    /**
     * @param  list<string>  $limiters
     */
    public function enforce(Request $request, array $limiters): ?JsonResponse
    {
        $entries = [];
        foreach ($limiters as $name) {
            foreach (Arr::wrap(RateLimiter::limiter($name)($request)) as $limit) {
                $entries[] = [$name, $limit->key, $limit];
            }
        }

        $retryAfter = 0;
        $blockedBy = null;
        foreach ($entries as [$name, $key, $limit]) {
            if (RateLimiter::tooManyAttempts($key, $limit->maxAttempts)) {
                $retryAfter = max($retryAfter, RateLimiter::availableIn($key));
                $blockedBy ??= $name;
            }
        }

        if ($blockedBy !== null) {
            $retryAfter = max(1, $retryAfter);
            // Who and where, never what was asked: the user and the company are ids, and the body or the query are never logged
            $user = $request->user()?->getAuthIdentifier();
            $this->events->log('auth.rate_limited', $request, $user === null ? null : (string) $user, $this->tenant->idOrNull(), ['limiter' => $blockedBy, 'retry_after' => $retryAfter]);

            return Problem::for($request, 'rate_limited', ['retry_after_seconds' => $retryAfter], ['Retry-After' => (string) $retryAfter]);
        }

        foreach ($entries as [, $key, $limit]) {
            RateLimiter::hit($key, $limit->decaySeconds);
        }

        return null;
    }
}
