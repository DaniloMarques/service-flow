<?php

namespace Tests\Support;

use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Foundation\Testing\TestCase;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Testing\TestResponse;

/**
 * A browser for in-process tests: it keeps cookies between requests, sends the XSRF header like the SPA does and,
 * before every request, drops the framework state that a new PHP-FPM process would not have (session store,
 * guards, scoped services). Sessions therefore travel only through the cookie and Valkey, as in production.
 * CSRF verification is real (the framework skips it under APP_ENV=testing, so the environment is switched).
 */
final class Browser
{
    /** @var array<string, string> cookie name => raw (encrypted) value */
    private array $cookies = [];

    /** @var array<string, string> */
    private array $headers = ['Accept' => 'application/json', 'Origin' => 'http://localhost'];

    public function __construct(private readonly TestCase $test)
    {
        app()['env'] = 'local';
    }

    public function withHeader(string $name, string $value): self
    {
        $this->headers[$name] = $value;

        return $this;
    }

    public function withoutHeader(string $name): self
    {
        unset($this->headers[$name]);

        return $this;
    }

    public function cookie(string $name): ?string
    {
        return $this->cookies[$name] ?? null;
    }

    /** @return list<string> */
    public function cookieNames(): array
    {
        return array_keys($this->cookies);
    }

    public function setCookie(string $name, string $rawValue): self
    {
        $this->cookies[$name] = $rawValue;

        return $this;
    }

    public function forgetCookie(string $name): self
    {
        unset($this->cookies[$name]);

        return $this;
    }

    /** Drops every cookie except the named ones (a device that lost its session cookie after the idle time). */
    public function keepOnly(string ...$names): self
    {
        $this->cookies = array_intersect_key($this->cookies, array_flip($names));

        return $this;
    }

    /** Id of the server side session behind the session cookie (decrypted like the framework does). */
    public function sessionId(): ?string
    {
        $name = collect($this->cookies)->keys()->first(fn (string $name): bool => str_ends_with($name, 'serviceflow_session'));
        if ($name === null) {
            return null;
        }

        return CookieValuePrefix::remove(app('encrypter')->decrypt(rawurldecode($this->cookies[$name]), false));
    }

    /**
     * The 2 hours of idle time passed: Valkey dropped the session. The browser still has its cookies.
     */
    public function idleTimePasses(): self
    {
        app('session')->driver()->getHandler()->destroy((string) $this->sessionId());

        return $this;
    }

    public function csrf(): TestResponse
    {
        return $this->get('/sanctum/csrf-cookie');
    }

    /** @param  array<string, mixed>  $data */
    public function get(string $uri, array $headers = []): TestResponse
    {
        return $this->call('GET', $uri, [], $headers);
    }

    /** @param  array<string, mixed>  $data */
    public function post(string $uri, array $data = [], array $headers = []): TestResponse
    {
        return $this->call('POST', $uri, $data, $headers);
    }

    /** @param  array<string, mixed>  $data */
    public function put(string $uri, array $data = [], array $headers = []): TestResponse
    {
        return $this->call('PUT', $uri, $data, $headers);
    }

    /** @param  array<string, mixed>  $data */
    public function patch(string $uri, array $data = [], array $headers = []): TestResponse
    {
        return $this->call('PATCH', $uri, $data, $headers);
    }

    /** @param  array<string, mixed>  $data */
    public function delete(string $uri, array $data = [], array $headers = []): TestResponse
    {
        return $this->call('DELETE', $uri, $data, $headers);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, string>  $headers
     */
    public function call(string $method, string $uri, array $data = [], array $headers = []): TestResponse
    {
        $body = in_array($method, ['GET', 'HEAD'], true) ? '' : (string) json_encode($data === [] ? new \stdClass : $data);

        return $this->send($method, $uri, $body, 'application/json', $headers);
    }

    /**
     * A request with a raw body (not JSON), to exercise content type and size rules.
     *
     * @param  array<string, string>  $headers
     */
    public function raw(string $method, string $uri, string $body, string $contentType, array $headers = [], ?int $declaredLength = null): TestResponse
    {
        return $this->send($method, $uri, $body, $contentType, $headers, $declaredLength);
    }

    /**
     * @param  array<string, string|null>  $headers
     */
    private function send(string $method, string $uri, string $body, string $contentType, array $headers, ?int $declaredLength = null): TestResponse
    {
        // What a new PHP-FPM process would not remember.
        $app = app();
        $app['session']->forgetDrivers();
        $app->forgetInstance('session.store');
        $app['auth']->forgetGuards();
        $app->forgetScopedInstances();
        Cookie::flushQueuedCookies();

        $headers = [...$this->headers, ...$headers];
        // The SPA reads XSRF-TOKEN and echoes it in X-XSRF-TOKEN (the cookie value is the encrypted token).
        if (! array_key_exists('X-XSRF-TOKEN', $headers) && isset($this->cookies['XSRF-TOKEN']) && ! in_array($method, ['GET', 'HEAD'], true)) {
            $headers['X-XSRF-TOKEN'] = rawurldecode($this->cookies['XSRF-TOKEN']);
        }

        $server = ['HTTP_ACCEPT' => 'application/json'];
        if ($body !== '') {
            $server['CONTENT_TYPE'] = $contentType;
            $server['CONTENT_LENGTH'] = (string) ($declaredLength ?? strlen($body));
        }
        foreach ($headers as $name => $value) {
            if ($value !== null) {
                $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
            }
        }

        $response = $this->test->call($method, $uri, [], $this->cookies, [], $server, $body);

        foreach ($response->baseResponse->headers->getCookies() as $cookie) {
            if ($cookie->getExpiresTime() !== 0 && $cookie->getExpiresTime() < time()) {
                unset($this->cookies[$cookie->getName()]);
            } else {
                $this->cookies[$cookie->getName()] = (string) $cookie->getValue();
            }
        }

        return $response;
    }

    /** Signs in through the real endpoints: CSRF cookie, then login. */
    public function login(string $email, string $password, bool $remember = false): TestResponse
    {
        $this->csrf();

        return $this->post('/api/v1/auth/login', ['email' => $email, 'password' => $password, 'remember' => $remember]);
    }
}
