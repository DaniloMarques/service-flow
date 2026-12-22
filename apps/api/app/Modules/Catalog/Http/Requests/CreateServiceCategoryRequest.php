<?php

namespace App\Modules\Catalog\Http\Requests;

use App\Support\Http\ApiRequest;

/** The body of `POST /service-categories`. The schema is closed: `company_id`, `id` or anything else is a 422 `field_not_allowed` (US-SEC-03, US-SEC-11). */
class CreateServiceCategoryRequest extends ApiRequest
{
    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'min:1', 'max:100'],
            'sort_order' => ['sometimes', 'integer:strict', 'between:0,100000'],
            'is_active' => ['sometimes', 'boolean:strict'],
        ];
    }
}
