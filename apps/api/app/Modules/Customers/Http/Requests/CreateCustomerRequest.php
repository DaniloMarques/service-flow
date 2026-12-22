<?php

namespace App\Modules\Customers\Http\Requests;

use App\Support\Http\ApiRequest;
use App\Support\PhoneNumber;

/**
 * The body of `POST /customers` (CreateCustomerRequest of the contract). The schema is closed: `company_id`, `id`, `created_by` or
 * anything else is a 422 `field_not_allowed` (US-SEC-03, US-SEC-11). The document is only checked for its shape here; the check
 * digits and the type of person are the Action's, because they depend on the customer.
 */
class CreateCustomerRequest extends ApiRequest
{
    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'type' => ['required', 'string', 'in:individual,company'],
            'name' => ['required', 'string', 'min:1', 'max:200'],
            'trade_name' => ['nullable', 'string', 'max:200'],
            'document' => ['nullable', 'string', 'max:20', 'regex:/^[0-9A-Za-z.\/-]*$/'],
            'email' => ['nullable', 'string', 'email', 'max:254'],
            'phone' => ['nullable', 'string', 'max:25', self::phoneRule(...)],
            'internal_notes' => ['nullable', 'string', 'max:5000'],
        ];
    }

    /** The phone must look like one: digits and separators, 8 to 15 digits. */
    public static function phoneRule(string $attribute, mixed $value, callable $fail): void
    {
        PhoneNumber::rule($attribute, $value, $fail);
    }
}
