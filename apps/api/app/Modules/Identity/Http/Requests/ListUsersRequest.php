<?php

namespace App\Modules\Identity\Http\Requests;

use App\Support\Http\Listing\ListRequest;
use Illuminate\Validation\Rule;

class ListUsersRequest extends ListRequest
{
    protected function sortableFields(): array
    {
        return ['name', 'email', 'joined_at'];
    }

    protected function defaultSort(): string
    {
        return 'name';
    }

    protected function filterRules(): array
    {
        return [
            'search' => ['sometimes', 'string', 'max:100'],
            'role' => ['sometimes', 'string', Rule::in(['owner', 'administrator', 'dispatcher', 'technician', 'customer'])],
            'status' => ['sometimes', 'string', Rule::in(['active', 'inactive', 'all'])],
            'has_technician_profile' => self::FLAG,
        ];
    }
}
