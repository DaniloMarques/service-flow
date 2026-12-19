<?php

namespace App\Modules\Identity\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Route middleware "limit-company:name" for limiters keyed by company (invitations, 50 per hour). It runs after
 * `tenant`, because the key comes from the tenant context, never from the client (conventions.md 9: the order is
 * 429 by IP and user, 401, then the 429 by company).
 */
final class ApplyCompanyRateLimit
{
    public function __construct(private readonly RateLimitGate $gate) {}

    public function handle(Request $request, Closure $next, string ...$limiters): Response
    {
        return $this->gate->enforce($request, array_values($limiters)) ?? $next($request);
    }
}
