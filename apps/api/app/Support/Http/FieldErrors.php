<?php

namespace App\Support\Http;

use Illuminate\Contracts\Validation\Validator;

/**
 * Maps the failed validation rules of Laravel to the stable field error codes (conventions.md 3.5).
 * Custom rules report the code itself as the message (for example "password_too_common").
 */
final class FieldErrors
{
    /** Laravel rule name => field error code (Max and Min are resolved by type below). */
    private const RULE_CODES = [
        'Required' => 'required',
        'RequiredWith' => 'required',
        'Filled' => 'required',
        'Email' => 'email_invalid',
        'Unique' => 'email_taken',
        'In' => 'invalid_choice',
        'Size' => 'out_of_range',
    ];

    /**
     * @return array<string, list<array{code: string, message: string}>>
     */
    public static function from(Validator $validator, string $locale): array
    {
        $errors = [];
        $failed = $validator->failed();

        foreach ($validator->errors()->messages() as $field => $messages) {
            $rules = array_keys($failed[$field] ?? []);

            foreach (array_values($messages) as $index => $message) {
                $code = ProblemCatalog::isFieldCode($message)
                    ? $message
                    : self::codeForRule((string) ($rules[$index] ?? ''), $validator, $field);

                $errors[$field][] = ['code' => $code, 'message' => ProblemCatalog::fieldMessage($code, $locale)];
            }
        }

        return $errors;
    }

    private static function codeForRule(string $rule, Validator $validator, string $field): string
    {
        if ($rule === 'Max') {
            return 'too_long';
        }
        if ($rule === 'Min') {
            return 'too_short';
        }
        if ($rule === 'Between') {
            return 'out_of_range';
        }

        return self::RULE_CODES[$rule] ?? 'invalid_format';
    }
}
