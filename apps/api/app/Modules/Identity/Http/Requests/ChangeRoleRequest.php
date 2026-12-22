<?php

namespace App\Modules\Identity\Http\Requests;

use App\Modules\Identity\Rbac\RoleHierarchy;
use App\Support\Http\ApiRequest;
use Illuminate\Validation\Rule;

class ChangeRoleRequest extends ApiRequest
{
    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return ['role_key' => ['required', 'string', Rule::in(RoleHierarchy::ASSIGNABLE)]];
    }
}
