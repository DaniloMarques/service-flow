<?php

namespace App\Modules\Identity\Http\Requests;

use App\Support\Http\ApiRequest;

/**
 * Name (a new account) and password (the one to set, or the current one of an existing account). Whether the name is required
 * and whether the password follows the policy depends on the account the token belongs to, which only the action knows.
 */
class AcceptInvitationRequest extends ApiRequest
{
    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'nullable', 'string', 'max:150'],
            'password' => ['required', 'string', 'max:1024'],
        ];
    }
}
