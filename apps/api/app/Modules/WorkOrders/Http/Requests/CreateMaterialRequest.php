<?php

namespace App\Modules\WorkOrders\Http\Requests;

use App\Support\Http\ApiRequest;

/**
 * The body of `POST /work-orders/{id}/materials` (CreateMaterialRequest): a description, a quantity and a cost as decimal STRINGS (a JSON number is a
 * 422), a unit. The sums (a product above the ceiling, a quantity of zero) and `unit_cost` for whoever has no `finance.view` are the Action's,
 * after the state of the order. The total of the line is not an input (BR-SEC-09): the key is refused as any other that is not in the contract.
 */
class CreateMaterialRequest extends ApiRequest
{
    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'description' => ['required', 'string', 'max:255'],
            'quantity' => ['required', 'string', 'regex:/^\d{1,7}(\.\d{1,3})?$/'],
            'unit' => ['sometimes', 'nullable', 'string', 'max:20'],
            'unit_cost' => ['sometimes', 'nullable', 'string', 'regex:/^\d{1,10}(\.\d{1,2})?$/'],
        ];
    }
}
