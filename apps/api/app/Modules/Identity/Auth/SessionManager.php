<?php

namespace App\Modules\Identity\Auth;

use App\Modules\Identity\Http\SessionActiveCompanyResolver;
use App\Modules\Identity\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cookie;

/**
 * Everything the application stores in the server side session and the rules that read it back
 * (ADR-0003, auth-authz.md 6). The session lives in Valkey with a TTL equal to the idle time (2 h); the
 * absolute limit is a timestamp inside it and is enforced by EnforceSessionLimits.
 */
final class SessionManager
{
    public const STARTED_AT = 'auth_started_at';

    public const ABSOLUTE_EXPIRES_AT = 'absolute_expires_at';

    public const REMEMBER = 'remember';

    public const REMEMBER_TOKEN_ID = 'remember_token_id';

    public const FINGERPRINT = 'password_fingerprint';

    /** Marks a session that this server created: a cookie without it points to a session that no longer exists. */
    public const SEEN = 'sf_seen';

    public function __construct(private readonly RememberTokens $remembers, private readonly CookiePolicy $cookies) {}

    /**
     * Opens an authenticated session: regenerates the session id and the CSRF token (anti fixation),
     * records the limits and, with "remember me", issues the device token and its cookie.
     */
    public function start(Request $request, User $user, string $companyId, bool $remember): void
    {
        $remembered = $remember ? $this->remembers->issue((string) $user->getKey()) : null;
        $this->open($request, $user, $companyId, $remembered->issuedAt ?? CarbonImmutable::now(), $remembered?->expiresAt, $remembered?->id);

        if ($remembered !== null) {
            Cookie::queue($this->cookies->rememberCookie($remembered->cookieValue(), $remembered->expiresAt));
        }
    }

    /**
     * Rebuilds a session from a valid remember token. The limit is inherited, not renewed: auth_started_at is the
     * moment the token was issued and the absolute limit is its expiry.
     */
    public function restore(Request $request, User $user, string $companyId, RememberedDevice $device): void
    {
        $this->open($request, $user, $companyId, $device->issuedAt, $device->expiresAt, $device->tokenId);
    }

    private function open(Request $request, User $user, string $companyId, CarbonImmutable $startedAt, ?CarbonImmutable $rememberExpiresAt, ?string $tokenId): void
    {
        $session = $request->session();

        Auth::guard('web')->login($user);
        $session->regenerate(true);
        $session->regenerateToken();

        $absolute = $rememberExpiresAt ?? $startedAt->addMinutes((int) config('serviceflow.session.absolute_minutes'));

        $session->put([
            SessionActiveCompanyResolver::SESSION_KEY => $companyId,
            self::STARTED_AT => $startedAt->getTimestamp(),
            self::ABSOLUTE_EXPIRES_AT => $absolute->getTimestamp(),
            self::REMEMBER => $tokenId !== null,
            self::REMEMBER_TOKEN_ID => $tokenId,
            self::FINGERPRINT => self::fingerprint($user),
            self::SEEN => true,
        ]);
    }

    /**
     * Ends the session on this device. A remembered device loses its token too; other devices are untouched.
     */
    public function end(Request $request): void
    {
        $session = $request->session();
        $tokenId = $session->get(self::REMEMBER_TOKEN_ID);

        if (is_string($tokenId)) {
            $this->remembers->revoke($tokenId);
        }

        Auth::guard('web')->logout();
        $session->invalidate();
        // A fresh anonymous session with its own CSRF token: the client can post (login) right after a logout.
        $session->regenerateToken();
        $session->put(self::SEEN, true);
        Cookie::queue($this->cookies->forgetRememberCookie());
    }

    /** Called after the password changed: the session in use keeps working, every other one stops matching. */
    public function refreshFingerprint(Request $request, User $user): void
    {
        $request->session()->put(self::FINGERPRINT, self::fingerprint($user));
    }

    public static function fingerprint(User $user): string
    {
        return hash_hmac('sha256', (string) $user->getAuthPassword(), (string) config('app.key'));
    }

    /**
     * The session block of the contract (SessionInfo). The idle limit moves with every request; the
     * absolute limit never does.
     *
     * @return array{idle_expires_at: string, absolute_expires_at: string, remember: bool}
     */
    public function info(Request $request): array
    {
        $session = $request->session();
        $idle = CarbonImmutable::now()->addMinutes((int) config('session.lifetime'));
        $absolute = CarbonImmutable::createFromTimestampUTC((int) $session->get(self::ABSOLUTE_EXPIRES_AT, $idle->getTimestamp()));

        return [
            'idle_expires_at' => $idle->utc()->format('Y-m-d\TH:i:s\Z'),
            'absolute_expires_at' => $absolute->utc()->format('Y-m-d\TH:i:s\Z'),
            'remember' => (bool) $session->get(self::REMEMBER, false),
        ];
    }
}
