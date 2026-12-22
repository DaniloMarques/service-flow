<?php

namespace App\Support\Http;

use Illuminate\Validation\Validator;

/**
 * A PATCH request is the creation request with every field optional and at least one field sent (`minProperties: 1` of the
 * contract). The class that uses it extends the creation request, so the fields are written once.
 */
trait AsPatch
{
    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        $relaxed = [];
        foreach (parent::rules() as $field => $rules) {
            $relaxed[$field] = ['sometimes', ...array_values(array_filter($rules, fn (mixed $rule): bool => $rule !== 'required'))];
        }

        return $relaxed;
    }

    public function withValidator(Validator $validator): void
    {
        parent::withValidator($validator);

        $validator->after(function (Validator $validator): void {
            if ($this->json()->all() === []) {
                $validator->errors()->add('body', 'required');
            }
        });
    }
}
