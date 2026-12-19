<?php

namespace App\Modules\Identity\Http\Middleware;

use App\Modules\Identity\Auth\CookiePolicy;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sets the cookie name and the Secure flag for this request before any cookie is read or written.
 * HTTPS gets "__Host-serviceflow_session" with Secure; local HTTP gets the plain name. HttpOnly, SameSite=Lax,
 * Path=/ and no Domain always apply (the last two are what "__Host-" requires).
 */
final class ConfigureCookiePolicy
{
    public function __construct(private readonly CookiePolicy $cookies) {}

    public function handle(Request $request, Closure $next): Response
    {
        config([
            'session.cookie' => $this->cookies->sessionCookieName(),
            'session.secure' => $this->cookies->secure(),
            'session.http_only' => true,
            'session.same_site' => 'lax',
            'session.path' => '/',
            'session.domain' => null,
            'session.partitioned' => false,
        ]);

        return $next($request);
    }
}
