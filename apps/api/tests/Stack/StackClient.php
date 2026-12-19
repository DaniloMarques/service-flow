<?php

namespace Tests\Stack;

use RuntimeException;

/**
 * A small browser for the proof against the running stack. It speaks real HTTP (curl) to Nginx and keeps a cookie jar
 * that applies the cookie rules a browser applies, because curl itself does NOT enforce them:
 *  - "__Host-" cookies are accepted only when received over HTTPS with Secure, Path=/ and no Domain attribute;
 *  - Secure cookies are sent only over HTTPS (the conservative reading; browsers relax it for localhost);
 *  - HttpOnly cookies are never visible to "JavaScript" (the XSRF-TOKEN cookie is, and is echoed in X-XSRF-TOKEN).
 * The names and attributes the server sends are recorded so tests can assert on them.
 */
final class StackClient
{
    /** @var array<string, array{value: string, secure: bool, httpOnly: bool}> */
    private array $jar = [];

    /** @var list<string> raw Set-Cookie header lines of every response, newest last */
    public array $setCookieLog = [];

    /** @var list<string> cookies a browser would have refused */
    public array $rejectedCookies = [];

    public function __construct(public readonly string $baseUrl)
    {
        if (! function_exists('curl_init')) {
            throw new RuntimeException('The curl extension is required.');
        }
    }

    public function isHttps(): bool
    {
        return str_starts_with($this->baseUrl, 'https://');
    }

    /**
     * @param  array<string, mixed>|null  $json
     * @param  array<string, string>  $headers
     */
    public function request(string $method, string $path, ?array $json = null, array $headers = [], bool $xsrf = true): StackResponse
    {
        $headers = ['Accept' => 'application/json', 'Origin' => $this->baseUrl, ...$headers];
        if ($json !== null) {
            $headers['Content-Type'] = 'application/json';
        }
        if ($xsrf && $method !== 'GET' && ! array_key_exists('X-XSRF-TOKEN', $headers) && isset($this->jar['XSRF-TOKEN'])) {
            $headers['X-XSRF-TOKEN'] = urldecode($this->jar['XSRF-TOKEN']['value']);
        }

        $cookie = $this->cookieHeader();
        if ($cookie !== '') {
            $headers['Cookie'] = $cookie;
        }

        $handle = curl_init($this->baseUrl.$path);
        $received = [];
        curl_setopt_array($handle, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTPHEADER => array_map(fn (string $name, string $value): string => "$name: $value", array_keys($headers), $headers),
            CURLOPT_HEADERFUNCTION => function ($handle, string $line) use (&$received): int {
                $received[] = rtrim($line, "\r\n");

                return strlen($line);
            },
        ]);
        if ($json !== null) {
            curl_setopt($handle, CURLOPT_POSTFIELDS, json_encode($json, JSON_THROW_ON_ERROR));
        }
        if ($this->isHttps()) {
            // The self signed certificate of `make certs` is the trust anchor: a real TLS verification, not -k.
            curl_setopt($handle, CURLOPT_CAINFO, (string) getenv('STACK_CA_FILE'));
            curl_setopt($handle, CURLOPT_SSL_VERIFYPEER, true);
            curl_setopt($handle, CURLOPT_SSL_VERIFYHOST, 2);
        }

        $started = microtime(true);
        $body = curl_exec($handle);
        $elapsed = microtime(true) - $started;
        if ($body === false) {
            throw new RuntimeException('Request failed: '.curl_error($handle));
        }
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);

        $response = new StackResponse($status, $received, (string) $body, $elapsed);
        foreach ($response->setCookies() as $line) {
            $this->store($line);
        }

        return $response;
    }

    /** @param  array<string, string>  $headers */
    public function get(string $path, array $headers = []): StackResponse
    {
        return $this->request('GET', $path, null, $headers);
    }

    /** @param  array<string, mixed>  $json */
    public function post(string $path, array $json = [], array $headers = []): StackResponse
    {
        return $this->request('POST', $path, $json, $headers);
    }

    public function csrf(): StackResponse
    {
        return $this->get('/sanctum/csrf-cookie');
    }

    public function login(string $email, string $password, bool $remember = false): StackResponse
    {
        $this->csrf();

        return $this->post('/api/v1/auth/login', ['email' => $email, 'password' => $password, 'remember' => $remember]);
    }

    /** @return list<string> */
    public function cookieNames(): array
    {
        return array_keys($this->jar);
    }

    public function cookieValue(string $name): ?string
    {
        return $this->jar[$name]['value'] ?? null;
    }

    public function dropCookie(string $name): void
    {
        unset($this->jar[$name]);
    }

    private function cookieHeader(): string
    {
        $pairs = [];
        foreach ($this->jar as $name => $cookie) {
            if ($cookie['secure'] && ! $this->isHttps()) {
                continue;
            }
            $pairs[] = $name.'='.$cookie['value'];
        }

        return implode('; ', $pairs);
    }

    private function store(string $line): void
    {
        $parts = array_map('trim', explode(';', $line));
        [$name, $value] = array_pad(explode('=', array_shift($parts), 2), 2, '');
        $attributes = [];
        foreach ($parts as $part) {
            [$key, $val] = array_pad(explode('=', $part, 2), 2, '');
            $attributes[strtolower($key)] = $val;
        }
        $this->setCookieLog[] = $line;

        $secure = array_key_exists('secure', $attributes);
        $expired = (isset($attributes['max-age']) && (int) $attributes['max-age'] <= 0)
            || (isset($attributes['expires']) && strtotime($attributes['expires']) !== false && strtotime($attributes['expires']) < time() && ! isset($attributes['max-age']));

        if (str_starts_with($name, '__Host-') && ! ($secure && $this->isHttps() && ($attributes['path'] ?? '') === '/' && ! array_key_exists('domain', $attributes))) {
            $this->rejectedCookies[] = $name;

            return;
        }
        if (str_starts_with($name, '__Secure-') && ! ($secure && $this->isHttps())) {
            $this->rejectedCookies[] = $name;

            return;
        }

        if ($expired) {
            unset($this->jar[$name]);

            return;
        }

        $this->jar[$name] = ['value' => $value, 'secure' => $secure, 'httpOnly' => array_key_exists('httponly', $attributes)];
    }
}
