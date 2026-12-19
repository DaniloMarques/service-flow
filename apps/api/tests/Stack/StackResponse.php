<?php

namespace Tests\Stack;

final class StackResponse
{
    /** @param  list<string>  $rawHeaders */
    public function __construct(
        public readonly int $status,
        private readonly array $rawHeaders,
        public readonly string $body,
        public readonly float $seconds,
    ) {}

    /** @return array<string, mixed>|null */
    public function json(): ?array
    {
        $decoded = json_decode($this->body, true);

        return is_array($decoded) ? $decoded : null;
    }

    public function header(string $name): ?string
    {
        $found = null;
        foreach ($this->rawHeaders as $line) {
            if (stripos($line, $name.':') === 0) {
                $found = trim(substr($line, strlen($name) + 1));
            }
        }

        return $found;
    }

    /** @return list<string> every value of a header, in order (a header sent twice shows twice) */
    public function headerValues(string $name): array
    {
        $values = [];
        foreach ($this->rawHeaders as $line) {
            if (stripos($line, $name.':') === 0) {
                $values[] = trim(substr($line, strlen($name) + 1));
            }
        }

        return $values;
    }

    /** @return list<string> lower case names of the headers of the final response, without the status line */
    public function headerNames(): array
    {
        // curl reports every response of the exchange (100-continue, redirects): keep the last block only
        $names = [];
        foreach ($this->rawHeaders as $line) {
            if (str_starts_with($line, 'HTTP/')) {
                $names = [];

                continue;
            }
            if (str_contains($line, ':')) {
                $names[] = strtolower(trim(explode(':', $line, 2)[0]));
            }
        }

        return array_values(array_unique($names));
    }

    /** @return list<string> */
    public function setCookies(): array
    {
        $cookies = [];
        foreach ($this->rawHeaders as $line) {
            if (stripos($line, 'Set-Cookie:') === 0) {
                $cookies[] = trim(substr($line, 11));
            }
        }

        return $cookies;
    }

    /** The Set-Cookie line of one cookie, or null. */
    public function setCookie(string $name): ?string
    {
        foreach ($this->setCookies() as $line) {
            if (str_starts_with($line, $name.'=')) {
                return $line;
            }
        }

        return null;
    }

    public function code(): ?string
    {
        return $this->json()['code'] ?? null;
    }
}
