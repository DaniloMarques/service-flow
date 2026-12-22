<?php

namespace App\Support\Http;

use Carbon\CarbonImmutable;
use Throwable;

/**
 * Validation rule of an instant as the API reads it (conventions.md 3.1): RFC 3339 with a `Z` or an offset, such as `2026-12-16T21:00:00Z`.
 * A date without time or zone, a text Carbon would guess at ("tomorrow"), an impossible date and a year outside 2000 to 2100 are refused
 * before any date library sees them, so a hostile value is a 422 and never a 500. Use it as `InstantRule::rule(...)` in a rule list.
 */
final class InstantRule
{
    private const FORMAT = '/^(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2}):(\d{2})(\.\d{1,6})?(Z|[+-]\d{2}:\d{2})$/';

    /** The rule, as a first-class callable in a rule list: `InstantRule::rule(...)`. */
    public static function rule(string $attribute, mixed $value, callable $fail): void
    {
        if (! is_string($value) || preg_match(self::FORMAT, $value, $parts) !== 1) {
            $fail('invalid_format');

            return;
        }

        if ((int) $parts[1] < 2000 || (int) $parts[1] > 2100) {
            $fail('out_of_range');

            return;
        }

        if (self::parse($value) === null) {
            $fail('invalid_format');
        }
    }

    /** The instant, in UTC; null when the text is not one. */
    public static function parse(string $value): ?CarbonImmutable
    {
        try {
            $parsed = CarbonImmutable::createFromFormat(str_contains($value, '.') ? 'Y-m-d\TH:i:s.uP' : 'Y-m-d\TH:i:sP', $value);
        } catch (Throwable) {
            return null;
        }

        // Carbon corrects an impossible date ("2026-02-30") instead of refusing it: the text must come back as it was written
        if ($parsed === null || ! checkdate((int) $parsed->format('m'), (int) $parsed->format('d'), (int) $parsed->format('Y')) || ! self::sameDate($value, $parsed)) {
            return null;
        }

        return $parsed->utc();
    }

    private static function sameDate(string $text, CarbonImmutable $parsed): bool
    {
        return substr($text, 0, 10) === $parsed->format('Y-m-d') && substr($text, 11, 8) === $parsed->format('H:i:s');
    }
}
