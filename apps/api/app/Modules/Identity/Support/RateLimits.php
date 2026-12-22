<?php

namespace App\Modules\Identity\Support;

use App\Modules\Identity\Auth\AccountDirectory;
use App\Modules\Identity\Auth\LoginThrottle;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Named limiters of conventions.md 9 and auth-authz.md 12. Values come from config/serviceflow.php (env).
 * Counters live in their own Valkey logical database (cache store "limiter"). Keys never hold a plain e-mail.
 */
final class RateLimits
{
    public static function register(): void
    {
        RateLimiter::for('login', function (Request $request): array {
            $pair = LoginThrottle::pair(self::email($request), (string) $request->ip());
            $limits = [
                Limit::perMinute(self::cfg('login_per_email_ip_per_minute'))->by('login:ei:'.$pair),
                Limit::perMinute(self::cfg('login_per_ip_per_minute'))->by('login:ip:'.$request->ip()),
            ];

            // Delay after repeated failures: a limit of zero attempts for as long as the lock key lives.
            if (RateLimiter::attempts(LoginThrottle::lockKey($pair)) > 0) {
                $limits[] = Limit::perMinutes((int) config('serviceflow.rate_limits.login_delay_minutes'), 0)->by(LoginThrottle::lockKey($pair));
            }

            return $limits;
        });

        RateLimiter::for('password-reset', fn (Request $request): array => [
            Limit::perHour(self::cfg('password_reset_per_email_per_hour'))->by('reset:email:'.hash('sha256', self::email($request))),
            Limit::perHour(self::cfg('password_reset_per_ip_per_hour'))->by('reset:ip:'.$request->ip()),
        ]);

        // BR-SEC-02 sets no own limit for the submit: 10 per hour per IP is a [PROPOSTA] of the contract.
        RateLimiter::for('reset-password', fn (Request $request): Limit => Limit::perHour(self::cfg('reset_password_per_ip_per_hour'))->by('reset-submit:ip:'.$request->ip()));

        RateLimiter::for('register-company', fn (Request $request): Limit => Limit::perHour(self::cfg('register_company_per_ip_per_hour'))->by('register:ip:'.$request->ip()));

        RateLimiter::for('invitation-accept', fn (Request $request): Limit => Limit::perMinute(self::cfg('invitation_accept_per_ip_per_minute'))->by('invite-accept:ip:'.$request->ip()));

        RateLimiter::for('api-anonymous', fn (Request $request): Limit => Limit::perMinute(self::cfg('api_anonymous_per_ip_per_minute'))->by('anon:ip:'.$request->ip()));

        // After the session: keyed by user (and by company for invitations, evaluated once the tenant exists).
        RateLimiter::for('api-authenticated', fn (Request $request): Limit => Limit::perMinute(self::cfg('api_authenticated_per_user_per_minute'))->by('user:'.($request->user()?->getAuthIdentifier() ?? $request->ip())));

        // Logo upload URL and confirmation (BR-SEC-02), on top of the general limit of the user
        RateLimiter::for('upload-url', fn (Request $request): Limit => Limit::perMinute(self::cfg('upload_url_per_user_per_minute'))->by('upload-url:user:'.($request->user()?->getAuthIdentifier() ?? $request->ip())));

        // Search by document: two windows per user, evaluated once the tenant exists. An invalid document counts as well.
        RateLimiter::for('customer-search', function (Request $request): array {
            $user = (string) ($request->user()?->getAuthIdentifier() ?? $request->ip());

            return [
                Limit::perMinute(self::cfg('customer_search_per_user_per_minute'))->by('customer-search:minute:user:'.$user),
                Limit::perHour(self::cfg('customer_search_per_user_per_hour'))->by('customer-search:hour:user:'.$user),
            ];
        });

        RateLimiter::for('invitation-send', fn (Request $request): Limit => Limit::perHour(self::cfg('invitation_send_per_company_per_hour'))->by('invite-send:company:'.app(TenantContext::class)->idOrNull()));
    }

    private static function cfg(string $key): int
    {
        return (int) config('serviceflow.rate_limits.'.$key);
    }

    private static function email(Request $request): string
    {
        $email = $request->input('email');

        return is_string($email) ? AccountDirectory::normalizeEmail($email) : '';
    }
}
