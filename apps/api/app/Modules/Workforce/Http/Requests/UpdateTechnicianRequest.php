<?php

namespace App\Modules\Workforce\Http\Requests;

use App\Support\Http\AsPatch;

/** The body of `PATCH /technicians/{id}`: phone and specialties, at least one. The user cannot change (`user_id` is a 422 `field_not_allowed`). */
class UpdateTechnicianRequest extends CreateTechnicianRequest
{
    use AsPatch {
        rules as private patchRules;
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        $rules = $this->patchRules();
        unset($rules['user_id']);

        return $rules;
    }
}
