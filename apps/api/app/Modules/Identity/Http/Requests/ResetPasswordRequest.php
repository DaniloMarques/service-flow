<?php

namespace App\Modules\Identity\Http\Requests;

use App\Modules\Identity\Rules\StrongPassword;
use App\Support\Http\ApiRequest;

class ResetPasswordRequest extends ApiRequest
{
    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'token' => ['required', 'string', 'min:20', 'max:200'],
            'email' => ['required', 'string', 'email', 'max:254'],
            'password' => ['required', 'string', 'max:128', new StrongPassword],
        ];
    }
}
