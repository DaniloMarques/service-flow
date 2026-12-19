<?php

namespace App\Modules\Identity\Http\Requests;

use App\Support\Http\ApiRequest;

class ForgotPasswordRequest extends ApiRequest
{
    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return ['email' => ['required', 'string', 'email', 'max:254']];
    }
}
