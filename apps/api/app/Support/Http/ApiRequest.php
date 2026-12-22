<?php

namespace App\Support\Http;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Base of the API Form Requests (BR-SEC-01, conventions.md 2.7 and 6): the schema is closed, so any JSON
 * property that is not a validated field is a 422 `field_not_allowed` instead of being ignored in silence. Only the BODY is validated
 * (a write route takes nothing from the query), and text with a NUL byte or bytes that are not UTF-8 is a 422.
 * A request that reads its query (the DELETE of a contact) overrides `validationData()`.
 */
abstract class ApiRequest extends FormRequest
{
    use RejectsUnsafeText;

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    abstract public function rules(): array;

    /** @return array<string, mixed> */
    public function validationData(): array
    {
        return $this->json()->all();
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator): void {
            foreach (array_diff(array_keys($this->json()->all()), array_keys($this->rules())) as $field) {
                $validator->errors()->add((string) $field, 'field_not_allowed');
            }
        });
    }
}
