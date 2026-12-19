<?php

namespace App\Modules\Identity\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Identity\Actions\ResetPassword;
use App\Modules\Identity\Http\Requests\ResetPasswordRequest;
use Illuminate\Http\Response;

class ResetPasswordController extends Controller
{
    public function __invoke(ResetPasswordRequest $request, ResetPassword $action): Response
    {
        $action->handle(
            $request,
            (string) $request->validated('email'),
            (string) $request->validated('token'),
            (string) $request->validated('password'),
        );

        return response()->noContent();
    }
}
