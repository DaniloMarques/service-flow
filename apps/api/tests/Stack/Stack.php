<?php

namespace Tests\Stack;

use Illuminate\Encryption\Encrypter;
use Redis;
use RuntimeException;

/**
 * Environment of the stack tests: URLs, Valkey of the development stack (to expire a session the way its TTL
 * would, and to look at limiter keys), and a few helpers. Everything here talks to the real, running containers.
 */
final class Stack
{
    /** @return array<string, string> */
    public static function urls(): array
    {
        return array_filter([
            'http' => (string) getenv('STACK_HTTP_URL'),
            'https' => (string) getenv('STACK_HTTPS_URL'),
        ], fn (string $url): bool => $url !== '');
    }

    public static function client(string $scheme): StackClient
    {
        return new StackClient(self::urls()[$scheme] ?? throw new RuntimeException("No URL for $scheme"));
    }

    public static function valkey(int $database): Redis
    {
        $redis = new Redis;
        $redis->connect((string) getenv('REDIS_HOST'), (int) getenv('REDIS_PORT'));
        $redis->select($database);

        return $redis;
    }

    public static function limiterDb(): int
    {
        return (int) getenv('REDIS_LIMITER_DB');
    }

    /** Empties the rate limiter counters of the development stack (only that logical database). */
    public static function resetLimiter(): void
    {
        self::valkey(self::limiterDb())->flushDB();
    }

    /** Deletes the server side session behind a session cookie: what Valkey does when the 2 h of idle time pass. */
    public static function expireSession(StackClient $client): void
    {
        $cookie = $client->cookieValue('__Host-serviceflow_session') ?? $client->cookieValue('serviceflow_session');
        $key = base64_decode(substr((string) getenv('APP_KEY'), 7));
        $encrypter = new Encrypter($key, 'AES-256-CBC');
        $plain = $encrypter->decrypt(urldecode((string) $cookie), false);
        $sessionId = substr($plain, strpos($plain, '|') + 1);

        $redis = self::valkey((int) getenv('REDIS_SESSION_DB'));
        $deleted = 0;
        foreach ($redis->keys('*'.$sessionId) as $found) {
            $deleted += $redis->del($found);
        }
        if ($deleted === 0) {
            throw new RuntimeException('Session not found in Valkey.');
        }
    }

    /** A fictitious, unique e-mail for one run. */
    public static function email(string $prefix): string
    {
        return $prefix.'.'.bin2hex(random_bytes(4)).'@example.test';
    }

    public static function password(): string
    {
        return 'a long and unusual passphrase '.random_int(1000, 9999);
    }

    /** Registers a company through the API and leaves the client signed in. The account is deleted by StackAccounts::forgetRegistered(). @return array{email: string, password: string, company_id: string} */
    public static function register(StackClient $client, string $label): array
    {
        $email = self::email($label);
        $password = self::password();
        $client->csrf();
        $response = $client->post('/api/v1/auth/register-company', ['company_name' => "G08 $label", 'name' => "Owner $label", 'email' => $email, 'password' => $password]);
        if ($response->status !== 201) {
            throw new RuntimeException("Signup failed ({$response->status}): {$response->body}");
        }

        $account = ['email' => $email, 'password' => $password, 'company_id' => (string) ($response->json()['data']['company']['id'] ?? '')];
        StackAccounts::remember($account);

        return $account;
    }
}
