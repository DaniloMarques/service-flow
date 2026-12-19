<?php

namespace App\Modules\Identity\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Identity\Actions\AttemptLogin;
use App\Modules\Identity\Http\Requests\LoginRequest;
use App\Modules\Identity\Http\Responses\MeResponse;
use Illuminate\Http\JsonResponse;

class LoginController extends Controller
{
    public function __invoke(LoginRequest $request, AttemptLogin $login, MeResponse $me): JsonResponse
    {
        $user = $login->handle(
            $request,
            (string) $request->validated('email'),
            (string) $request->validated('password'),
            (bool) $request->validated('remember', false),
        );

        return $me->make($request, $user);
    }
}
