<?php

namespace App\Modules\WorkOrders\Http\Requests;

use App\Support\Http\RejectsUnsafeText;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Query of `GET /work-orders/board` (getWorkOrderBoard): the filters of the list (without the tabs and the status: the columns are the
 * statuses), `include_closed` and `limit` (cards per column, 1 to 100, 25 by default; more is a 422).
 */
class BoardRequest extends FormRequest
{
    use RejectsUnsafeText;

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            ...OrderFilterRules::common(),
            'customer_id' => ['sometimes', 'uuid'],
            'include_closed' => ['sometimes', 'in:true,false,1,0'],
            'limit' => ['sometimes', 'integer', 'between:1,100'],
        ];
    }

    /**
     * The filters of the board as the queries read them.
     *
     * @return array<string, mixed>
     */
    public function boardFilters(): array
    {
        return OrderFilterRules::parsed(array_diff_key($this->validated(), array_flip(['include_closed', 'limit'])));
    }

    public function includeClosed(): bool
    {
        return filter_var($this->validated('include_closed', false), FILTER_VALIDATE_BOOLEAN);
    }

    public function limit(): int
    {
        return (int) $this->validated('limit', 25);
    }
}
