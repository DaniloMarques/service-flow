<?php

namespace App\Modules\Identity\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Session\TokenMismatchException;
use Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sanctum SPA rule (conventions.md 8.1): a browser mutation that names its origin must name one of the stateful
 * domains (config sanctum.stateful). A foreign Origin or Referer is a 419, the same answer as a bad CSRF token.
 * Requests with neither header (curl, server side calls) are left to the CSRF token check that follows.
 */
final class EnsureTrustedOrigin
{
    public function handle(Request $request, Closure $next): Response
    {
        $isMutation = ! in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true);
        $names = $request->headers->has('Origin') || $request->headers->has('Referer');

        if ($isMutation && $names && ! EnsureFrontendRequestsAreStateful::fromFrontend($request)) {
            throw new TokenMismatchException('Untrusted origin.');
        }

        return $next($request);
    }
}
