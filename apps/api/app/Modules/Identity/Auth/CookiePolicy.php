<?php

namespace App\Modules\Identity\Auth;

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * Cookie names and attributes per request scheme (ADR-0003 item 6).
 * The same app answers on HTTP (local 8088) and HTTPS (8443). Browsers refuse a "__Host-" cookie that is not
 * Secure, so the prefix follows the scheme: HTTPS gets "__Host-" and Secure; plain HTTP gets neither.
 * Mode "strict" forces both (production, HTTPS only); mode "plain" never uses the prefix (documented fallback).
 * "__Host-" also requires Path=/ and no Domain attribute, which is how every cookie here is built.
 */
final class CookiePolicy
{
    public const HOST_PREFIX = '__Host-';

    /** Resolved per call: the object may outlive one request (tests, workers). */
    private function request(): Request
    {
        return app('request');
    }

    public function secure(): bool
    {
        return $this->mode() === 'strict' || $this->request()->isSecure();
    }

    public function prefixed(): bool
    {
        return match ($this->mode()) {
            'strict' => true,
            'plain' => false,
            default => $this->request()->isSecure(),
        };
    }

    public function sessionCookieName(): string
    {
        return $this->name((string) config('serviceflow.session.cookie_name'));
    }

    public function rememberCookieName(): string
    {
        return $this->name((string) config('serviceflow.session.remember_cookie_name'));
    }

    public function rememberCookie(string $value, \DateTimeInterface $expiresAt): Cookie
    {
        return new Cookie($this->rememberCookieName(), $value, $expiresAt, '/', null, $this->secure(), true, false, 'lax');
    }

    public function forgetRememberCookie(): Cookie
    {
        return new Cookie($this->rememberCookieName(), '', 1, '/', null, $this->secure(), true, false, 'lax');
    }

    private function name(string $base): string
    {
        return ($this->prefixed() ? self::HOST_PREFIX : '').$base;
    }

    private function mode(): string
    {
        return (string) config('serviceflow.session.cookie_mode', 'auto');
    }
}
