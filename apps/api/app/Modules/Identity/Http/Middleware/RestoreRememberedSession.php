<?php

namespace App\Modules\Identity\Http\Middleware;

use App\Modules\Identity\Auth\AccountDirectory;
use App\Modules\Identity\Auth\AuthEvents;
use App\Modules\Identity\Auth\CookiePolicy;
use App\Modules\Identity\Auth\RememberedDevice;
use App\Modules\Identity\Auth\RememberTokens;
use App\Modules\Identity\Auth\SessionManager;
use App\Modules\Identity\Models\User;
use App\Support\Http\ProblemRenderer;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;
use Symfony\Component\HttpFoundation\Response;

/**
 * The server side "recaller". Runs when the session has no signed in user and the device cookie is present:
 * it looks the token up in `user_remember_tokens` and, if it is valid and the account still has an active link,
 * builds a new session whose auth_started_at is the token's issued_at and whose absolute limit is its expires_at.
 * The 30 days are never renewed by coming back. An expired token answers `session_expired`; an unknown (revoked)
 * one answers `session_revoked`. Laravel's own recaller (users.remember_token) is not used: that value is one per
 * user, so a logout on one device would end all of them.
 */
final class RestoreRememberedSession
{
    public function __construct(
        private readonly RememberTokens $remembers,
        private readonly SessionManager $sessions,
        private readonly AccountDirectory $accounts,
        private readonly CookiePolicy $cookies,
        private readonly AuthEvents $events,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (! Auth::guard('web')->check()) {
            $value = $request->cookies->get($this->cookies->rememberCookieName());

            if (is_string($value) && $value !== '') {
                $this->restore($request, $value);
            }
        }

        return $next($request);
    }

    private function restore(Request $request, string $value): void
    {
        $lookup = $this->remembers->find($value);

        if (! $lookup->isValid()) {
            $request->attributes->set(ProblemRenderer::AUTH_FAILURE_ATTRIBUTE, $lookup->state === 'expired' ? 'session_expired' : 'session_revoked');
            Cookie::queue($this->cookies->forgetRememberCookie());

            return;
        }

        $token = $lookup->token;
        $user = $token === null ? null : User::query()->find($token->user_id);
        $companyId = $user instanceof User ? $this->accounts->defaultCompanyId($user) : null;

        if ($token === null || ! $user instanceof User || $companyId === null) {
            // The account lost every active link (BR-USR-06): the device is revoked.
            if ($token !== null) {
                $this->remembers->revoke((string) $token->getKey());
            }
            $request->attributes->set(ProblemRenderer::AUTH_FAILURE_ATTRIBUTE, 'session_revoked');
            Cookie::queue($this->cookies->forgetRememberCookie());

            return;
        }

        $this->sessions->restore($request, $user, $companyId, RememberedDevice::from($token));
        $this->remembers->touch($token);
        $this->events->log('auth.session.restored', $request, (string) $user->getKey(), $companyId);
    }
}
