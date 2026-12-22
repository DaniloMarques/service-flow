<?php

namespace App\Modules\Catalog\Http\Requests;

use App\Support\Http\Listing\ListRequest;

/** Query of `GET /services`: `search` (a fragment of the name), `category_id`, `include_inactive`, `include_archived`, `sort` (name, estimated_duration_minutes, created_at). */
class ListServicesRequest extends ListRequest
{
    protected function sortableFields(): array
    {
        return ['name', 'estimated_duration_minutes', 'created_at'];
    }

    protected function defaultSort(): string
    {
        return 'name';
    }

    protected function filterRules(): array
    {
        return [
            'search' => ['sometimes', 'string', 'min:1', 'max:100'],
            'category_id' => ['sometimes', 'string', 'uuid'],
            'include_inactive' => self::FLAG,
            'include_archived' => self::FLAG,
        ];
    }
}
