<?php

namespace App\Modules\Customers\Http\Requests;

use App\Support\Http\ApiRequest;

/** The body of `POST /customers/{id}/addresses` (BR-CUS-08): the UF is two capital letters and the CEP has eight digits (the mask is optional). */
class CreateAddressRequest extends ApiRequest
{
    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'label' => ['required', 'string', 'min:1', 'max:60'],
            'street' => ['required', 'string', 'min:1', 'max:200'],
            'number' => ['nullable', 'string', 'max:20'],
            'complement' => ['nullable', 'string', 'max:100'],
            'district' => ['nullable', 'string', 'max:100'],
            'city' => ['required', 'string', 'min:1', 'max:100'],
            'state' => ['required', 'string', 'regex:/^[A-Z]{2}$/'],
            'postal_code' => ['required', 'string', 'regex:/^\d{5}-?\d{3}$/'],
            'country' => ['sometimes', 'string', 'regex:/^[A-Z]{2}$/'],
            'access_notes' => ['nullable', 'string', 'max:1000'],
            'is_primary' => ['sometimes', 'boolean'],
        ];
    }
}
