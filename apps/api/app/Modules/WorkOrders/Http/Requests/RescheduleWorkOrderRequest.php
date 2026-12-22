<?php

namespace App\Modules\WorkOrders\Http\Requests;

use App\Modules\WorkOrders\Support\WorkOrderStatuses;
use App\Support\Http\ApiRequest;
use App\Support\Http\InstantRule;

/** The body of `POST /work-orders/{id}/reschedule` (RescheduleRequest): the shape only; the date and the reason are required by the Action after the state. */
class RescheduleWorkOrderRequest extends ApiRequest
{
    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'expected_status' => ['required', 'string', 'in:'.implode(',', WorkOrderStatuses::ALL)],
            'scheduled_at' => ['bail', 'sometimes', 'nullable', 'string', InstantRule::rule(...)],
            'reason' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'estimated_duration_minutes' => ['sometimes', 'nullable', 'integer', 'between:5,1440'],
        ];
    }
}
