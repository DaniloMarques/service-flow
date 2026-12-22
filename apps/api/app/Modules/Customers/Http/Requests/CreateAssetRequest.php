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
            'installed_on' => ['nullable', 'date_format:Y-m-d'],
            'installation_address_id' => ['nullable', 'uuid'],
        ];
    }
}
