<?php

namespace App\Modules\Identity\Http\Requests;

use App\Support\Http\ApiRequest;

class LogoConfirmRequest extends ApiRequest
{
    /** @return array<string, list<string>> */
    public function rules(): array
    {
        return ['upload_id' => ['required', 'string', 'min:20', 'max:2000']];
    }
}
