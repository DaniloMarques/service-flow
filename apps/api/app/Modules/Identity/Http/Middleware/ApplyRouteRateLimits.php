<?php

namespace App\Modules\Identity\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * First middleware of the stateful group: the 429 is decided before cookies, session and CSRF run, so an
 * attacker hammering login gets 429 even with no valid CSRF token. The limiters of a route come
 * from its name (config serviceflow.rate_limit_routes) and are keyed by IP or by e-mail, which are known before
 * any session exists. Limits keyed by user or company run later (ApplyAuthenticatedRateLimit).
 */
final class ApplyRouteRateLimits
{
    public function __construct(private readonly RateLimitGate $gate) {}

    public function handle(Request $request, Closure $next): Response
    {
        $name = $request->route()?->getName();
        /** @var list<string> $limiters */
        $limiters = is_string($name) ? (config('serviceflow.rate_limit_routes')[$name] ?? []) : [];

        return ($limiters !== [] ? $this->gate->enforce($request, $limiters) : null) ?? $next($request);
    }
}
