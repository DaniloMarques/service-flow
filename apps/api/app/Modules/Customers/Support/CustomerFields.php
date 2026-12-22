<?php

namespace App\Modules\Customers\Support;

use App\Support\PhoneNumber;
use Illuminate\Validation\ValidationException;

/**
 * The plain fields of a customer after validation: names trimmed, the e-mail in lower case (BR-CUS-06), the phone as digits with the
 * country code, and the two rules that need more than one field: a customer needs an e-mail or a phone (BR-CUS-01) and only a
 * business has a trade name.
 */
final class CustomerFields
{
    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed> name, trade_name, email, phone, internal_notes (only the keys that were sent)
     */
    public static function forCreate(array $data): array
    {
        $fields = self::normalize($data);
        foreach (['trade_name', 'email', 'phone', 'internal_notes'] as $optional) {
            $fields[$optional] ??= null;
        }

        self::assertConsistent((string) $data['type'], $fields);

        return $fields;
    }

    /**
     * The changes of an update merged over the current values, checked as a whole.
     *
     * @param  array<string, mixed>  $data  the validated body
     * @param  array<string, mixed>  $current  the stored name, trade_name, email, phone, internal_notes
     * @return array<string, mixed> the fields to write (only the ones that were sent)
     */
    public static function forUpdate(string $type, array $data, array $current): array
    {
        $changes = self::normalize($data);
        self::assertConsistent($type, [...$current, ...$changes]);

        return $changes;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private static function normalize(array $data): array
    {
        $fields = [];

        if (array_key_exists('name', $data)) {
            $fields['name'] = trim((string) $data['name']);
        }
        foreach (['trade_name', 'internal_notes'] as $text) {
            if (array_key_exists($text, $data)) {
                $value = is_string($data[$text]) ? trim($data[$text]) : null;
                $fields[$text] = $value === '' ? null : $value;
            }
        }
        if (array_key_exists('email', $data)) {
            $email = is_string($data['email']) ? mb_strtolower(trim($data['email'])) : null;
            $fields['email'] = $email === '' ? null : $email;
        }
        if (array_key_exists('phone', $data)) {
            $fields['phone'] = PhoneNumber::normalize(is_string($data['phone']) ? $data['phone'] : null);
        }

        return $fields;
    }

    /**
     * @param  array<string, mixed>  $fields
     *
     * @throws ValidationException
     */
    private static function assertConsistent(string $type, array $fields): void
    {
        if (($fields['email'] ?? null) === null && ($fields['phone'] ?? null) === null) {
            throw ValidationException::withMessages(['email' => ['contact_required']]);
        }
        if ($type !== 'company' && ($fields['trade_name'] ?? null) !== null) {
            throw ValidationException::withMessages(['trade_name' => ['field_not_allowed']]);
        }
    }
}
