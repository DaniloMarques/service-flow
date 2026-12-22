<?php

namespace App\Modules\WorkOrders\Http\Requests;

use App\Modules\WorkOrders\Support\WorkOrderStatuses;
use App\Support\Http\ApiRequest;

/** The body of `POST /work-orders/{id}/reassign` (ReassignRequest): the shape only; the technician and the reason are required by the Action after the state. */
class ReassignWorkOrderRequest extends ApiRequest
{
    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'expected_status' => ['required', 'string', 'in:'.implode(',', WorkOrderStatuses::ALL)],
            'technician_id' => ['sometimes', 'nullable', 'uuid'],
            'reason' => ['sometimes', 'nullable', 'string', 'max:1000'],
        ];
    }
}
