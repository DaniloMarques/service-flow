<?php

namespace App\Support;

/**
 * Phone numbers as the customer stores them (BR-CUS-06): digits only with the country code. A national number of 10 or 11 digits
 * gets the code of Brazil (55); a number written with "+" keeps its own country code. The company has no country setting in the
 * MVP, so Brazil is the default.
 */
final class PhoneNumber
{
    private const DEFAULT_COUNTRY_CODE = '55';

    /** Only digits and the usual separators, 8 to 15 digits (E.164 allows 15). */
    public static function isValid(string $raw): bool
    {
        if (preg_match('/^\+?[\d\s().\-]+$/', trim($raw)) !== 1) {
            return false;
        }
        $digits = strlen((string) preg_replace('/\D/', '', $raw));

        return $digits >= 8 && $digits <= 15;
    }

    /** Digits with the country code; null for null or an empty value. */
    public static function normalize(?string $raw): ?string
    {
        if ($raw === null || trim($raw) === '') {
            return null;
        }

        $digits = (string) preg_replace('/\D/', '', $raw);
        $international = str_starts_with(trim($raw), '+');

        return ! $international && in_array(strlen($digits), [10, 11], true) ? self::DEFAULT_COUNTRY_CODE.$digits : $digits;
    }

    /** A validation rule (a closure rule of a Form Request): the value must look like a phone number; its failure code is `invalid_format`. */
    public static function rule(string $attribute, mixed $value, callable $fail): void
    {
        if (is_string($value) && trim($value) !== '' && ! self::isValid($value)) {
            $fail('invalid_format');
        }
    }
}
