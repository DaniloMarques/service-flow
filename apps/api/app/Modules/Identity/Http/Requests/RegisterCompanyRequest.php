<?php

namespace App\Modules\Identity\Http\Requests;

use App\Modules\Identity\Auth\AccountDirectory;
use App\Modules\Identity\Rules\StrongPassword;
use App\Support\Http\ApiRequest;
use Closure;

class RegisterCompanyRequest extends ApiRequest
{
    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'company_name' => ['required', 'string', 'min:2', 'max:150'],
            'name' => ['required', 'string', 'min:2', 'max:150'],
            'email' => [
                'bail', 'required', 'string', 'email', 'max:254',
                // Signup is the one place where an existing e-mail is told (BR-USR-01).
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (is_string($value) && app(AccountDirectory::class)->emailTaken($value)) {
                        $fail('email_taken');
                    }
                },
            ],
            'password' => ['required', 'string', 'max:128', new StrongPassword],
        ];
    }
}
