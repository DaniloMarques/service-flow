<?php

namespace App\Modules\Customers\Http\Requests;

use App\Support\Http\ApiRequest;

/** The body of `POST /customers/{id}/contacts`: name, role, e-mail or phone, and whether it is the primary one (BR-CUS-07). */
class CreateContactRequest extends ApiRequest
{
    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'min:1', 'max:150'],
            'role_title' => ['nullable', 'string', 'max:100'],
            'email' => ['nullable', 'string', 'email', 'max:254'],
            'phone' => ['nullable', 'string', 'max:25', CreateCustomerRequest::phoneRule(...)],
            'is_primary' => ['sometimes', 'boolean'],
        ];
    }
}
