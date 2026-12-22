<?php

namespace App\Modules\Catalog\Http\Requests;

use App\Support\Http\Listing\ListRequest;

/** Query of `GET /service-categories`: `include_inactive`, `include_archived`, `sort` (sort_order, name, created_at), `page`, `per_page`. */
class ListServiceCategoriesRequest extends ListRequest
{
    protected function sortableFields(): array
    {
        return ['sort_order', 'name', 'created_at'];
    }

    protected function defaultSort(): string
    {
        return 'sort_order,name';
    }

    protected function filterRules(): array
    {
        return ['include_inactive' => self::FLAG, 'include_archived' => self::FLAG];
    }
}
