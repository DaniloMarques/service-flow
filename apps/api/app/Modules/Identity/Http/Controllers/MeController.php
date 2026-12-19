<?php

namespace App\Modules\Identity\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Identity\Actions\UpdateProfile;
use App\Modules\Identity\Http\Requests\UpdateProfileRequest;
use App\Modules\Identity\Http\Responses\MeResponse;
use App\Modules\Identity\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MeController extends Controller
{
    public function show(Request $request, MeResponse $me): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return $me->make($request, $user);
    }

    public function update(UpdateProfileRequest $request, UpdateProfile $updateProfile, MeResponse $me): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return $me->make($request, $updateProfile->handle($user, (string) $request->validated('name')));
    }
}
