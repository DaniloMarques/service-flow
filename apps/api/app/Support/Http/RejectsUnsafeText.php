<?php

namespace App\Support\Http;

use Illuminate\Validation\ValidationException;

/**
 * Text the database cannot keep as it was sent: a NUL byte, which PostgreSQL refuses in `text` and the driver cuts at, and
 * bytes that are not UTF-8. They are a 422 `invalid_format` on the field, in the body and in the query alike: never a 500, and never
 * a value stored shorter than the one that was validated. The check runs BEFORE the rules (`prepareForValidation`), so no rule
 * (a date parsed by Carbon, a number cast by a driver) ever sees the hostile value.
 */
trait RejectsUnsafeText
{
    /** The request is refused with a 422 for the first unsafe strings it carries. */
    protected function prepareForValidation(): void
    {
        $fields = self::unsafeTextFields($this->validationData());
        if ($fields !== []) {
            throw ValidationException::withMessages(array_fill_keys($fields, ['invalid_format']));
        }
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return list<string> dotted names of the fields with unsafe text
     */
    private static function unsafeTextFields(array $data, string $prefix = ''): array
    {
        $fields = [];
        foreach ($data as $key => $value) {
            $name = $prefix.$key;
            if (is_array($value)) {
                $fields = [...$fields, ...self::unsafeTextFields($value, $name.'.')];
            } elseif (is_string($value) && (str_contains($value, "\0") || ! mb_check_encoding($value, 'UTF-8'))) {
                $fields[] = $name;
            }
        }

        return $fields;
    }
}
