<?php

namespace App\Modules\Identity\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Identity\Actions\ChangePassword;
use App\Modules\Identity\Http\Requests\ChangePasswordRequest;
use App\Modules\Identity\Models\User;
use Illuminate\Http\Response;

class ChangePasswordController extends Controller
{
    public function __invoke(ChangePasswordRequest $request, ChangePassword $changePassword): Response
    {
        /** @var User $user */
        $user = $request->user();
        $changePassword->handle($request, $user, (string) $request->validated('current_password'), (string) $request->validated('password'));

        return response()->noContent();
    }
}
