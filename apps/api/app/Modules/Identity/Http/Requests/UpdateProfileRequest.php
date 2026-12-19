<?php

namespace App\Modules\Identity\Http\Requests;

use App\Support\Http\ApiRequest;

class UpdateProfileRequest extends ApiRequest
{
    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return ['name' => ['required', 'string', 'min:2', 'max:150']];
    }
}
