<?php

namespace App\Modules\Identity\Http\Middleware;

use App\Modules\Identity\Auth\SessionManager;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Responses to a signed in user carry the session limits for the client timer (conventions.md 3.3) and
 * `Cache-Control: no-store` (BR-TEN-09). The idle instant moves with every request; the absolute one never does.
 */
final class AttachSessionHeaders
{
    public function __construct(private readonly SessionManager $sessions) {}

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if ($request->hasSession() && Auth::guard('web')->check()) {
            $info = $this->sessions->info($request);
            $response->headers->set('X-Session-Idle-Expires-At', $info['idle_expires_at']);
            $response->headers->set('X-Session-Absolute-Expires-At', $info['absolute_expires_at']);
            $response->headers->set('Cache-Control', 'no-store, private');
        }

        return $response;
    }
}
