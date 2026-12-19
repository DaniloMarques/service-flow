<?php

namespace App\Modules\Identity\Http\Middleware;

use App\Modules\Identity\Auth\AuthEvents;
use App\Modules\Identity\Auth\SessionManager;
use App\Modules\Identity\Models\User;
use App\Support\Http\ProblemRenderer;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Per request session rules (auth-authz.md 6):
 *  - absolute limit: 12 h from the sign in, or 30 days from the device token issue; "keep alive" never moves it;
 *  - password fingerprint: a password change or reset elsewhere makes this session `session_revoked` (BR-USR-07);
 *  - a session cookie whose server side session is gone (idle time passed) is `session_expired`.
 * The 2 h idle limit itself is the TTL of the session in Valkey, renewed by every request. The link of the active
 * company is revalidated by the `tenant` middleware (BR-USR-06). The 401 happens later, in `auth`, using the code
 * recorded here.
 */
final class EnforceSessionLimits
{
    public function __construct(private readonly SessionManager $sessions, private readonly AuthEvents $events) {}

    public function handle(Request $request, Closure $next): Response
    {
        $session = $request->session();
        $cookieName = (string) config('session.cookie');
        $hadCookie = $request->cookies->has($cookieName);
        $known = (bool) $session->get(SessionManager::SEEN, false);

        if ($hadCookie && ! $known && ! Auth::guard('web')->check() && ! $request->attributes->has(ProblemRenderer::AUTH_FAILURE_ATTRIBUTE)) {
            // The browser sent a session id that this server does not know any more.
            $request->attributes->set(ProblemRenderer::AUTH_FAILURE_ATTRIBUTE, 'session_expired');
        }

        $session->put(SessionManager::SEEN, true);

        $user = Auth::guard('web')->user();
        if ($user instanceof User) {
            $reason = $this->violation($request, $user);

            if ($reason !== null) {
                $this->events->log('auth.session.ended', $request, (string) $user->getKey(), null, ['reason' => $reason]);
                $this->sessions->end($request);
                $request->attributes->set(ProblemRenderer::AUTH_FAILURE_ATTRIBUTE, $reason);
            }
        }

        return $next($request);
    }

    private function violation(Request $request, User $user): ?string
    {
        $session = $request->session();
        $absolute = (int) $session->get(SessionManager::ABSOLUTE_EXPIRES_AT, 0);

        if ($absolute === 0 || CarbonImmutable::now()->getTimestamp() >= $absolute) {
            return 'session_expired';
        }

        if (! hash_equals((string) $session->get(SessionManager::FINGERPRINT, ''), SessionManager::fingerprint($user))) {
            return 'session_revoked';
        }

        return null;
    }
}
