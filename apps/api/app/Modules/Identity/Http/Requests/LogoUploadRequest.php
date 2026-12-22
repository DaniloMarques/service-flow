<?php

namespace App\Modules\Identity\Http\Requests;

use App\Modules\Files\Branding\LogoUploads;
use App\Support\Http\ApiRequest;
use Illuminate\Validation\Rule;

/** The declared type and size of the logo to upload (LogoUploadRequest of the contract). SVG is not an option. */
class LogoUploadRequest extends ApiRequest
{
    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'content_type' => ['required', 'string', Rule::in(LogoUploads::TYPES)],
            'size_bytes' => ['required', 'integer', 'min:1', 'max:'.LogoUploads::MAX_BYTES],
        ];
    }
}
