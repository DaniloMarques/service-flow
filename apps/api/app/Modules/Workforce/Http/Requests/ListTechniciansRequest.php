<?php

namespace App\Modules\Workforce\Http\Requests;

use App\Support\Http\Listing\ListRequest;

/** Query of `GET /technicians`: `search` (part of the name), `status` (active, inactive, all), `include_archived`, `sort` (name, created_at), `page`, `per_page`. */
class ListTechniciansRequest extends ListRequest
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
            'search' => ['sometimes', 'string', 'max:100'],
            'status' => ['sometimes', 'string', 'in:active,inactive,all'],
            'include_archived' => self::FLAG,
        ];
    }
}
