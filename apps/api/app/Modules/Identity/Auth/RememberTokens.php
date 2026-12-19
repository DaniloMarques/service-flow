<?php

namespace App\Modules\Identity\Auth;

use App\Modules\Identity\Models\RememberToken;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * Server side "remember me". One row per device. The expiry is fixed at issue time
 * (issued_at + 30 days) and never renewed: restoring a session inherits issued_at as auth_started_at.
 * The cookie carries "id.secret"; only the SHA-256 of the secret is stored and compared in constant time.
 */
final class RememberTokens
{
    public function issue(string $userId): IssuedRememberToken
    {
        $issuedAt = CarbonImmutable::now();
        $expiresAt = $issuedAt->addDays((int) config('serviceflow.session.remember_days'));
        $secret = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');

        $row = RememberToken::query()->create([
            'user_id' => $userId,
            'token_hash' => hash('sha256', $secret),
            'issued_at' => $issuedAt,
            'expires_at' => $expiresAt,
        ]);

        $this->trimDevices($userId);

        return new IssuedRememberToken((string) $row->getKey(), $secret, $issuedAt, $expiresAt);
    }

    /**
     * Looks the cookie value up. Never throws on garbage: a bad value is simply not found.
     */
    public function find(string $cookieValue): RememberLookup
    {
        [$id, $secret] = array_pad(explode('.', $cookieValue, 2), 2, '');

        if (! Str::isUuid($id) || $secret === '') {
            return RememberLookup::missing();
        }

        $row = RememberToken::query()->find($id);

        if ($row === null || ! hash_equals($row->token_hash, hash('sha256', $secret))) {
            return RememberLookup::missing();
        }

        if (CarbonImmutable::now()->greaterThanOrEqualTo($row->expires_at)) {
            return RememberLookup::expired($row);
        }

        return RememberLookup::valid($row);
    }

    public function touch(RememberToken $token): void
    {
        RememberToken::query()->whereKey($token->getKey())->update(['last_used_at' => now()]);
    }

    /** Logout on one device: the other devices stay remembered. */
    public function revoke(string $tokenId): void
    {
        RememberToken::query()->whereKey($tokenId)->delete();
    }

    /** Password change or reset (BR-USR-07): every device must sign in again. */
    public function revokeAll(string $userId): int
    {
        return RememberToken::query()->where('user_id', $userId)->delete();
    }

    /** Housekeeping: rows are kept for a grace period after expiry so "expired" stays distinguishable from "revoked". */
    public function pruneExpired(): int
    {
        $cutoff = CarbonImmutable::now()->subDays((int) config('serviceflow.session.remember_grace_days'));

        return RememberToken::query()->where('expires_at', '<', $cutoff)->delete();
    }

    private function trimDevices(string $userId): void
    {
        $max = (int) config('serviceflow.session.remember_max_devices');
        $surplus = RememberToken::query()->where('user_id', $userId)->orderByDesc('issued_at')->orderByDesc('id')->skip($max)->take(1000)->pluck('id');

        if ($surplus->isNotEmpty()) {
            RememberToken::query()->whereIn('id', $surplus)->delete();
        }
    }
}
