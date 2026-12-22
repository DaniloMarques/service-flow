<?php

namespace App\Modules\Identity\Invitations;

/**
 * The secret of an invitation link: 32 random bytes (256 bits, BR-USR-02) in URL safe base64, 43 characters. The database
 * keeps its SHA-256 in hexadecimal, enough for a value that is random and long (it is not a password).
 */
final class InvitationToken
{
    public static function generate(): string
    {
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }

    public static function hash(string $token): string
    {
        return hash('sha256', $token);
    }

    /** A malformed token is rejected before the database is asked (and answered like any other invalid one). */
    public static function isWellFormed(string $token): bool
    {
        return preg_match('/^[A-Za-z0-9_-]{43}$/', $token) === 1;
    }
}
