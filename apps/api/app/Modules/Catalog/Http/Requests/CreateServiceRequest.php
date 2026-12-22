<?php

namespace App\Modules\Catalog\Http\Requests;

use App\Support\Http\ApiRequest;

/**
 * The body of `POST /services` (CreateServiceRequest of the contract), with a closed schema. The duration is a whole number of
 * minutes from 5 to 1440 (BR-SVC-02); the price is a string of up to ten digits and two decimals, never negative (so `-1.00` fails
 * the pattern). Whether the category exists and is usable is the Action's, because it depends on the company.
 */
class CreateServiceRequest extends ApiRequest
{
    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'category_id' => ['required', 'string', 'uuid'],
            'name' => ['required', 'string', 'min:1', 'max:150'],
            'description' => ['sometimes', 'nullable', 'string', 'max:2000'],
            'estimated_duration_minutes' => ['sometimes', 'integer:strict', 'between:5,1440'],
            'reference_price' => ['sometimes', 'nullable', 'string', 'regex:/^\d{1,10}(\.\d{1,2})?$/'],
            'instructions' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'is_active' => ['sometimes', 'boolean:strict'],
        ];
    }
}
