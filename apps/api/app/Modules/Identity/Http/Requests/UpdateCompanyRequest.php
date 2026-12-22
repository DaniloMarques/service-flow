<?php

namespace App\Modules\Identity\Http\Requests;

use App\Support\Http\ApiRequest;
use Closure;
use DateTimeZone;
use Illuminate\Validation\Validator;

/** Partial update of the company (UpdateCompanyRequest of the contract): at least one field, closed schema, `null` clears phone and address. */
class UpdateCompanyRequest extends ApiRequest
{
    public function withValidator(Validator $validator): void
    {
        parent::withValidator($validator);

        // The "at least one field" rule of the contract (minProperties: 1), reported on the first field
        $validator->after(function (Validator $validator): void {
            if ($this->json()->all() === []) {
                $validator->errors()->add('name', 'required');
            }
        });
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'string', 'min:2', 'max:150'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:30'],
            'address' => ['sometimes', 'nullable', 'string', 'max:500'],
            'locale' => ['sometimes', 'string', 'in:pt-BR,en'],
            'currency_code' => ['sometimes', 'string', 'regex:/^[A-Z]{3}$/', function (string $attribute, mixed $value, Closure $fail): void {
                // The accepted list is an application rule (data-model.md): the currencies the product knows how to show.
                if (is_string($value) && ! in_array($value, (array) config('serviceflow.currencies'), true)) {
                    $fail('invalid_choice');
                }
            }],
            'timezone' => ['sometimes', 'string', 'max:64', function (string $attribute, mixed $value, Closure $fail): void {
                if (is_string($value) && ! in_array($value, DateTimeZone::listIdentifiers(), true)) {
                    $fail('invalid_choice');
                }
            }],
        ];
    }
}
