<?php

namespace App\Modules\Identity\Http;

use App\Modules\Identity\Contracts\ActiveCompanyResolver;
use App\Modules\Identity\Models\User;
use Illuminate\Http\Request;

/**
 * Reads the active company the login stores in the session (auth-authz.md 8).
 */
final class SessionActiveCompanyResolver implements ActiveCompanyResolver
{
    public const SESSION_KEY = 'active_company_id';

    public function resolve(Request $request, User $user): ?string
    {
        if (! $request->hasSession()) {
            return null;
        }

        $value = $request->session()->get(self::SESSION_KEY);

        return is_string($value) && $value !== '' ? $value : null;
    }
}
