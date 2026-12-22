<?php

namespace App\Modules\WorkOrders\Http\Requests;

use App\Support\Http\ApiRequest;
use Illuminate\Validation\Validator;

/** The body of `PATCH /work-orders/{id}/materials/{material_id}` (UpdateMaterialRequest): the same fields, each one optional, at least one. */
class UpdateMaterialRequest extends ApiRequest
{
    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'description' => ['sometimes', 'string', 'max:255'],
            'quantity' => ['sometimes', 'string', 'regex:/^\d{1,7}(\.\d{1,3})?$/'],
            'unit' => ['sometimes', 'nullable', 'string', 'max:20'],
            'unit_cost' => ['sometimes', 'nullable', 'string', 'regex:/^\d{1,10}(\.\d{1,2})?$/'],
        ];
    }

    public function withValidator(Validator $validator): void
    {
        parent::withValidator($validator);
        $validator->after(function (Validator $validator): void {
            if ($this->json()->all() === []) {
                $validator->errors()->add('description', 'required');
            }
        });
    }
}
