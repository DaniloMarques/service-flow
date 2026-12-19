<?php

namespace App\Modules\Identity\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Identity\Actions\RequestPasswordReset;
use App\Modules\Identity\Http\Requests\ForgotPasswordRequest;
use Illuminate\Http\JsonResponse;

class ForgotPasswordController extends Controller
{
    public function __invoke(ForgotPasswordRequest $request, RequestPasswordReset $action): JsonResponse
    {
        $action->handle($request, (string) $request->validated('email'));

        return response()->json(['data' => ['status' => 'accepted']], 202);
    }
}
