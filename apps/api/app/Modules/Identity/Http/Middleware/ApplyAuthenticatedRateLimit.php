<?php

namespace App\Modules\Identity\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route middleware "limit:name" for limiters keyed by user or company: it needs the session and, for companies,
 * the tenant, so it sits after `auth` (and after `tenant` for per-company limits). Precedence stays 429, 419, 401
 * for everything an IP can decide; a per-user count can only exist after the 401 check (conventions.md 9).
 */
final class ApplyAuthenticatedRateLimit
{
    public function __construct(private readonly RateLimitGate $gate) {}

    public function handle(Request $request, Closure $next, string ...$limiters): Response
    {
        return $this->gate->enforce($request, array_values($limiters)) ?? $next($request);
    }
}
