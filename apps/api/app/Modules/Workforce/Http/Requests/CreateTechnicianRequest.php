<?php

namespace App\Modules\Workforce\Http\Requests;

use App\Support\Http\ApiRequest;
use App\Support\PhoneNumber;

/**
 * The body of `POST /technicians` (CreateTechnicianRequest of the contract), with a closed schema: the futuro fields (certifications,
 * region, hours, availability, teams) and `company_id` are a 422 `field_not_allowed` (BR-TEC-02, AC-TEC-01-03). Whether the user is
 * a technician of this company is the Action's, because it depends on the company. At most 20 specialties of 60 characters, not
 * repeated whatever the case.
 */
class CreateTechnicianRequest extends ApiRequest
{
    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'user_id' => ['required', 'string', 'uuid'],
            'phone' => ['sometimes', 'nullable', 'string', 'max:25', PhoneNumber::rule(...)],
            'specialties' => ['sometimes', 'array', 'max:20'],
            'specialties.*' => ['required', 'string', 'min:1', 'max:60', 'distinct:ignore_case'],
        ];
    }
}
