<?php

namespace App\Modules\WorkOrders\Http\Requests;

use App\Modules\WorkOrders\Support\WorkOrderStatuses;
use App\Support\Http\Listing\CursorRequest;

/**
 * Query of `GET /work-orders/board/{status}` (getWorkOrderBoardColumn): the filters of the board again (the contract asks the client to repeat
 * them), `cursor` and `limit`. The status of the path is validated with the rest (422 `invalid_choice` on `status`).
 */
class BoardColumnRequest extends CursorRequest
{
    /** @return array<string, mixed> */
    public function validationData(): array
    {
        return [...parent::validationData(), 'status' => $this->route('status')];
    }

    /** @return array<string, mixed> */
    protected function filterRules(): array
    {
        return [
            'status' => ['required', 'string', 'in:'.implode(',', WorkOrderStatuses::ALL)],
            ...OrderFilterRules::common(),
            'customer_id' => ['sometimes', 'uuid'],
        ];
    }

    public function status(): string
    {
        return (string) $this->validated('status');
    }

    /**
     * @return array<string, mixed>
     */
    public function boardFilters(): array
    {
        return OrderFilterRules::parsed(array_diff_key($this->filters(), ['status' => true]));
    }
}
