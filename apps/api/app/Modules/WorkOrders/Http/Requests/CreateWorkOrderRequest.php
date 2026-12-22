<?php

namespace App\Modules\WorkOrders\Http\Requests;

use App\Support\Http\ApiRequest;
use App\Support\Http\InstantRule;

/**
 * The body of `POST /work-orders` (CreateWorkOrderRequest of the contract). The schema is closed (US-SEC-03, US-SEC-11): `company_id`,
 * `status`, `number`, `technician_id`, `scheduled_at` and anything else is a 422 `field_not_allowed`, so the status is always `open` and the
 * technician and the visit are later actions. The references are only checked for their shape here; that they belong to the company, the
 * customer, and are not archived is the Action's, inside the transaction that locks them.
 */
class CreateWorkOrderRequest extends ApiRequest
{
    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'customer_id' => ['required', 'uuid'],
            'address_id' => ['required', 'uuid'],
            'service_id' => ['required', 'uuid'],
            'description' => ['required', 'string', 'min:10', 'max:5000'],
            'contact_id' => ['nullable', 'uuid'],
            'asset_id' => ['nullable', 'uuid'],
            'priority' => ['sometimes', 'string', 'in:low,normal,high,urgent'],
            'due_at' => ['bail', 'nullable', 'string', InstantRule::rule(...)],
            'estimated_duration_minutes' => ['sometimes', 'integer', 'between:5,1440'],
        ];
    }
}
