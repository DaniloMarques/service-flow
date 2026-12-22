<?php

namespace App\Modules\WorkOrders\Http\Requests;

use App\Support\Http\ApiRequest;

/**
 * The body of `POST /work-orders/{id}/comments` (CreateCommentRequest): plain text of 1 to 5,000 characters (a text of blanks is the empty one, the
 * middleware trims it) and the visibility. That `customer` needs `work_orders.comment_public` is the Action's (403 `field_forbidden`).
 */
class CreateCommentRequest extends ApiRequest
{
    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'body' => ['required', 'string', 'max:5000'],
            'visibility' => ['sometimes', 'string', 'in:internal,customer'],
        ];
    }
}
