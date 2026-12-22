<?php

namespace App\Modules\Identity\Auth;

use Illuminate\Support\Facades\RateLimiter;

/**
 * Failure side of the login limits (BR-SEC-02): after N failures for the same e-mail and IP inside the window the
 * pair is locked for 15 minutes, and a locked pair answers 429 even with the right password. The request counters
 * (5 per minute per e-mail and IP, 20 per minute per IP) are plain limiters (see RateLimits).
 * Keys use a hash of the e-mail so no address is stored in Valkey.
 */
final class LoginThrottle
{
    public static function pair(string $email, string $ip): string
    {
        return hash('sha256', AccountDirectory::normalizeEmail($email)).'|'.$ip;
    }

    public static function failureKey(string $pair): string
    {
        return 'login:fail:'.$pair;
    }

    public static function lockKey(string $pair): string
    {
        return 'login:lock:'.$pair;
    }

    public function failed(string $email, string $ip): void
    {
        $pair = self::pair($email, $ip);
        $window = (int) config('serviceflow.rate_limits.login_failure_window_minutes') * 60;

        RateLimiter::hit(self::failureKey($pair), $window);

        if (RateLimiter::attempts(self::failureKey($pair)) >= (int) config('serviceflow.rate_limits.login_failures_before_delay')
            && RateLimiter::attempts(self::lockKey($pair)) === 0) {
            RateLimiter::hit(self::lockKey($pair), (int) config('serviceflow.rate_limits.login_delay_minutes') * 60);
        }
    }

    /** Seconds the pair is still locked for, or null when it is not (the same lock the login route answers 429 for). */
    public function lockedFor(string $email, string $ip): ?int
    {
        $key = self::lockKey(self::pair($email, $ip));

        return RateLimiter::attempts($key) > 0 ? max(1, RateLimiter::availableIn($key)) : null;
    }

    public function succeeded(string $email, string $ip): void
    {
        RateLimiter::clear(self::failureKey(self::pair($email, $ip)));
    }
}
