<?php

namespace App\Modules\Identity\Http\Middleware;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Request;
use Illuminate\Session\Middleware\StartSession;

/**
 * StartSession with two differences. The cookie name follows the scheme of the request (ConfigureCookiePolicy),
 * even when the session manager already built its store earlier. And the cookie outlives the server side session
 * (30 days against 2 h of idle time), so a request that arrives after the idle limit still carries the cookie and
 * can be answered `session_expired` instead of looking like a visitor who never signed in (FLW-14).
 */
class StartApiSession extends StartSession
{
    public function getSession(Request $request): Session
    {
        return tap(parent::getSession($request), function (Session $session) use ($request): void {
            $session->setName((string) config('session.cookie'));
            $session->setId($request->cookies->get($session->getName()));
        });
    }

    protected function getCookieExpirationDate(): CarbonImmutable
    {
        return CarbonImmutable::now()->addMinutes((int) config('serviceflow.session.cookie_lifetime_minutes'));
    }
}
