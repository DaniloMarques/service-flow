<?php

namespace App\Modules\Customers\Support;

use App\Support\PhoneNumber;
use Illuminate\Validation\ValidationException;

/** The fields of a contact after validation, and the rule that a contact has an e-mail or a phone (data-model.md). */
final class ContactFields
{
    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed> the keys that were sent: name, role_title, email, phone
     */
    public static function normalize(array $data): array
    {
        $fields = [];

        if (array_key_exists('name', $data)) {
            $fields['name'] = trim((string) $data['name']);
        }
        if (array_key_exists('role_title', $data)) {
            $role = is_string($data['role_title']) ? trim($data['role_title']) : null;
            $fields['role_title'] = $role === '' ? null : $role;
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
     * @param  array<string, mixed>  $fields  the whole contact, after the change
     *
     * @throws ValidationException `contact_required`
     */
    public static function assertReachable(array $fields): void
    {
        if (($fields['email'] ?? null) === null && ($fields['phone'] ?? null) === null) {
            throw ValidationException::withMessages(['email' => ['contact_required']]);
        }
    }
}
