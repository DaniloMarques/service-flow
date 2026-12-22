<?php

namespace App\Modules\Customers\Http\Requests;

use App\Support\Http\Listing\ListRequest;

/** Query of `GET /customers`: `search` (2 to 100 characters), `type`, `include_archived`, `sort` (name, created_at), `page`, `per_page`. */
class ListCustomersRequest extends ListRequest
{
    protected function sortableFields(): array
    {
        return ['name', 'created_at'];
    }

    protected function defaultSort(): string
    {
        return 'name';
    }

    protected function filterRules(): array
    {
        return [
            'search' => self::SEARCH,
            'type' => ['sometimes', 'string', 'in:individual,company'],
            'include_archived' => self::FLAG,
        ];
    }
}
