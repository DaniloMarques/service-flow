<?php

namespace App\Modules\Identity\Support;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Optional k-anonymity lookup at a public breached password service (ADR-0016, option C).
 * OFF by default: when enabled it sends the first 5 hex characters of the SHA-1 of the password to a third party
 * (never the password). Fail-open: if the service is down the password is accepted and a warning is logged
 * (without the password, its hash or the e-mail).
 */
final class PwnedPasswords
{
    public function isCompromised(string $password): bool
    {
        if (! (bool) config('serviceflow.passwords.pwned.enabled')) {
            return false;
        }

        $hash = strtoupper(sha1($password));
        $prefix = substr($hash, 0, 5);
        $suffix = substr($hash, 5);

        try {
            $response = Http::timeout((int) config('serviceflow.passwords.pwned.timeout_seconds'))
                ->withHeaders(['Add-Padding' => 'true'])
                ->get(config('serviceflow.passwords.pwned.url').$prefix);

            if (! $response->successful()) {
                throw new \RuntimeException('Unexpected status '.$response->status());
            }
        } catch (Throwable $e) {
            Log::warning('passwords.pwned_lookup_failed', ['exception' => $e::class]);

            return false;
        }

        foreach (preg_split('/\r\n|\n/', $response->body()) ?: [] as $line) {
            [$candidate, $count] = array_pad(explode(':', trim($line)), 2, '0');
            if (hash_equals($suffix, strtoupper($candidate)) && (int) $count > 0) {
                return true;
            }
        }

        return false;
    }
}
