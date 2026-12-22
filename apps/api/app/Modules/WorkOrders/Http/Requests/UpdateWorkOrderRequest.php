<?php

namespace App\Modules\WorkOrders\Http\Requests;

use App\Support\Http\AsPatch;

/**
 * The body of `PATCH /work-orders/{id}` (UpdateWorkOrderRequest of the contract): the fields of the creation, all optional and at least one, without
 * the duration, which only the actions of the agenda change (BR-WO-25: it is a `field_not_allowed`, like the status, the technician and the number).
 */
class UpdateWorkOrderRequest extends CreateWorkOrderRequest
{
    use AsPatch {
        rules as private patchRules;
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        $rules = $this->patchRules();
        unset($rules['estimated_duration_minutes']);

        return $rules;
    }
}
