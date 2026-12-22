<?php

namespace App\Modules\WorkOrders\Http\Requests;

use App\Modules\WorkOrders\Support\WorkOrderStatuses;
use App\Support\Http\ApiRequest;

/**
 * The body of `PUT /work-orders/{id}/result` (UpdateResultRequest): `expected_status` is optional, the two fields are the shape only. That a
 * result in `completed` is whole is the Action's, after the state.
 */
class UpdateWorkOrderResultRequest extends ApiRequest
{
    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'expected_status' => ['sometimes', 'string', 'in:'.implode(',', WorkOrderStatuses::ALL)],
            'result_summary' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'outcome' => ['sometimes', 'nullable', 'string', 'in:resolved,partially_resolved,unresolved'],
        ];
    }
}
