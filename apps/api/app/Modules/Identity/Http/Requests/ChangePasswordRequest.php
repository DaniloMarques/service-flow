<?php

namespace App\Modules\Identity\Http\Requests;

use App\Modules\Identity\Rules\StrongPassword;
use App\Support\Http\ApiRequest;

class ChangePasswordRequest extends ApiRequest
{
    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'current_password' => ['required', 'string', 'max:1024'],
            'password' => ['required', 'string', 'max:128', new StrongPassword],
        ];
    }
}
