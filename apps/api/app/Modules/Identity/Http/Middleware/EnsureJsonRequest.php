<?php

namespace App\Modules\Identity\Http\Middleware;

use App\Support\Http\Problem;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Bodies are JSON only (415) and at most 1 MB (413), decided before the session starts (conventions.md 6.2). */
final class EnsureJsonRequest
{
    private const MAX_BYTES = 1_048_576;

    public function handle(Request $request, Closure $next): Response
    {
        $length = (int) $request->headers->get('Content-Length', '0');

        if ($length > self::MAX_BYTES) {
            return Problem::for($request, 'payload_too_large');
        }

        if ($length > 0 && ! $request->isJson()) {
            return Problem::for($request, 'unsupported_media_type');
        }

        return $next($request);
    }
}
