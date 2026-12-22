<?php

namespace App\Modules\Customers\Http\Requests;

use App\Support\Http\AsPatch;

/** The body of `PATCH /customers/{id}`: the same fields, all optional, except `type`, which cannot change (so it is `field_not_allowed`). */
class UpdateCustomerRequest extends CreateCustomerRequest
{
    use AsPatch {
        rules as private patchRules;
    }

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        $rules = $this->patchRules();
        unset($rules['type']);

        return $rules;
    }
}
