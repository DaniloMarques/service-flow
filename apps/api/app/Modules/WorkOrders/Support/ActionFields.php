<?php

namespace App\Modules\WorkOrders\Support;

use App\Support\Http\InstantRule;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/**
 * The fields of an action of the workflow that are checked AFTER the state of the order (auth-authz.md 11, conventions.md 6.7): what is
 * required, how short a text may be, a date in the past. The Form Request only checks the shape (types, enums, lengths up to the maximum), so a
 * body that is well formed but asks for a transition the order cannot make is a 409, and only a transition it can make reaches these checks.
 * Every problem found is reported together (conventions.md 6.5).
 */
final class ActionFields
{
    /** BR-WO-23: an appointment may be at most this many minutes before now (the clock of the person who typed it). */
    public const PAST_TOLERANCE_MINUTES = 5;

    /** @var array<string, list<string>> */
    private array $errors = [];

    /** @param  array<string, mixed>  $data */
    public function __construct(private readonly array $data) {}

    /** A text that must be there, with at least `$min` characters once trimmed (`required`, `too_short`). */
    public function text(string $field, int $min = 1): ?string
    {
        $value = $this->value($field);
        if ($value === null) {
            $this->errors[$field][] = 'required';

            return null;
        }
        if (mb_strlen($value) < $min) {
            $this->errors[$field][] = 'too_short';

            return null;
        }

        return $value;
    }

    /** A text that may be missing; null then. */
    public function optionalText(string $field): ?string
    {
        return $this->value($field);
    }

    /** The value of a choice that must be there (the Form Request already checked it is one of the choices). */
    public function choice(string $field): ?string
    {
        $value = $this->data[$field] ?? null;
        if (! is_string($value) || $value === '') {
            $this->errors[$field][] = 'required';

            return null;
        }

        return $value;
    }

    /** An appointment: required, and not more than five minutes before `$now` (`date_in_past`, BR-WO-23). */
    public function appointment(string $field, CarbonImmutable $now): ?CarbonImmutable
    {
        $value = $this->data[$field] ?? null;
        if (! is_string($value) || $value === '') {
            $this->errors[$field][] = 'required';

            return null;
        }

        $at = InstantRule::parse($value);
        if ($at === null) {
            $this->errors[$field][] = 'invalid_format';

            return null;
        }
        if ($at->lessThan($now->subMinutes(self::PAST_TOLERANCE_MINUTES))) {
            $this->errors[$field][] = 'date_in_past';

            return null;
        }

        return $at;
    }

    /** Adds a problem the caller found itself. */
    public function fail(string $field, string $code): void
    {
        $this->errors[$field][] = $code;
    }

    /** @throws ValidationException when anything above failed */
    public function done(): void
    {
        if ($this->errors !== []) {
            throw ValidationException::withMessages($this->errors);
        }
    }

    private function value(string $field): ?string
    {
        $value = $this->data[$field] ?? null;

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }
}
