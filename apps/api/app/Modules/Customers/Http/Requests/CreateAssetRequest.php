<?php

namespace App\Modules\Customers\Http\Requests;

use App\Support\Http\ApiRequest;

/** The body of `POST /customers/{id}/assets` (BR-CUS-10): the serial number is unique per customer, the installation address is one of the customer's. */
class CreateAssetRequest extends ApiRequest
{
    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'asset_type' => ['required', 'string', 'min:1', 'max:100'],
            'brand' => ['nullable', 'string', 'max:100'],
            'model' => ['nullable', 'string', 'max:100'],
            'serial_number' => ['nullable', 'string', 'max:100'],
            'notes' => ['nullable', 'string', 'max:2000'],
            // A date PostgreSQL can keep, and one a unit can have been installed on: not year 0
            'installed_on' => ['bail', 'nullable', 'string', 'date_format:Y-m-d', 'after_or_equal:1900-01-01', 'before_or_equal:2100-12-31'],
            'installation_address_id' => ['nullable', 'uuid'],
        ];
    }
}
