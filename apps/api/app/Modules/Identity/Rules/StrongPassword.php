<?php

namespace App\Modules\Identity\Rules;

use App\Modules\Identity\Support\CommonPasswords;
use App\Modules\Identity\Support\PwnedPasswords;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Password policy of BR-USR-07: at least 12 characters, no composition rules, refuses common and
 * breached passwords. The failure message is the stable field code (conventions.md 3.5); the code never
 * mentions anyone else's data.
 */
final class StrongPassword implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value)) {
            return;
        }

        if (mb_strlen($value) < (int) config('serviceflow.passwords.min_length')) {
            $fail('password_too_short');

            return;
        }

        if (app(CommonPasswords::class)->contains($value)) {
            $fail('password_too_common');

            return;
        }

        if (app(PwnedPasswords::class)->isCompromised($value)) {
            $fail('password_compromised');
        }
    }
}
