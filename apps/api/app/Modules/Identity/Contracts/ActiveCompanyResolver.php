<?php

namespace App\Modules\Identity\Contracts;

use App\Modules\Identity\Models\User;
use Illuminate\Http\Request;

/**
 * Integration point with authentication: tells which company is active for the
 * authenticated user. The middleware still revalidates the active link on every request.
 */
interface ActiveCompanyResolver
{
    public function resolve(Request $request, User $user): ?string;
}
