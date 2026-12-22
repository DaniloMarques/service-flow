<?php

namespace App\Modules\Identity\Http\Requests;

use App\Support\Http\Listing\ListRequest;
use Illuminate\Validation\Rule;

class ListInvitationsRequest extends ListRequest
{
    protected function sortableFields(): array
    {
        return ['created_at', 'email', 'expires_at'];
    }

    protected function defaultSort(): string
    {
        return '-created_at';
    }

    protected function filterRules(): array
    {
        return [
            'status' => ['sometimes', 'string', Rule::in(['pending', 'accepted', 'expired'])],
            'search' => ['sometimes', 'string', 'max:100'],
        ];
    }
}
