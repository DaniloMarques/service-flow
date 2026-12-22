<?php

namespace App\Modules\Identity\Http\Requests;

use App\Modules\Identity\Rbac\RoleHierarchy;
use App\Support\Http\ApiRequest;
use Illuminate\Validation\Rule;

/** E-mail and role of an invitation: `owner` and `customer` are not in the list, so they are a 422 (BR-USR-03). */
class CreateInvitationRequest extends ApiRequest
{
    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'email' => ['required', 'string', 'email', 'max:254'],
            'role_key' => ['required', 'string', Rule::in(RoleHierarchy::ASSIGNABLE)],
        ];
    }
}
