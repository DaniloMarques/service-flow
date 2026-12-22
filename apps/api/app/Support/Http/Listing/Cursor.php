<?php

namespace App\Support\Http\Listing;

use App\Support\Http\ProblemException;

/**
 * The opaque cursor of a keyset list (ADR-0010, conventions.md 4): the sort values of the last item served, signed with the
 * application key and bound to the order of the list that issued it. The client must not read or build it; a forged,
 * truncated or foreign cursor is a 422 on the `cursor` field. The values only narrow a query that RLS and the tenant
 * scope already restrict, so the signature protects the contract, not the data.
 */
final class Cursor
{
    /**
     * @param  list<scalar|null>  $values  sort values of the last item, in the order of the list
     * @param  string  $scope  identifies the order of the list (columns and directions)
     */
    public static function encode(array $values, string $scope): string
    {
        $payload = self::base64(json_encode(['v' => $values, 's' => $scope], JSON_THROW_ON_ERROR));

        return $payload.'.'.self::sign($payload);
    }

    /**
     * @return list<scalar|null>
     */
    public static function decode(string $token, string $scope): array
    {
        [$payload, $signature] = array_pad(explode('.', $token, 2), 2, '');
        $data = hash_equals(self::sign($payload), $signature) ? json_decode((string) base64_decode(strtr($payload, '-_', '+/'), true), true) : null;

        if (! is_array($data) || ($data['s'] ?? null) !== $scope || ! is_array($data['v'] ?? null)) {
            throw new ProblemException('validation_failed', [
                'errors' => ['cursor' => [['code' => 'invalid_format', 'message' => 'O cursor é inválido ou expirou. Recarregue a lista.']]],
            ]);
        }

        return array_values($data['v']);
    }

    private static function sign(string $payload): string
    {
        return substr(hash_hmac('sha256', $payload, (string) config('app.key')), 0, 32);
    }

    private static function base64(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }
}
