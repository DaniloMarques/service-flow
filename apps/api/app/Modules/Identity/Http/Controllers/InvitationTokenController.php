<?php

namespace App\Modules\Identity\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Identity\Actions\AcceptInvitation;
use App\Modules\Identity\Actions\PreviewInvitation;
use App\Modules\Identity\Http\Requests\AcceptInvitationRequest;
use App\Modules\Identity\Http\Responses\MeResponse;
use Illuminate\Http\JsonResponse;

/** The two public routes of the invitation link (US-TEN-07): look at it, and accept it. No session exists yet. */
class InvitationTokenController extends Controller
{
    public function show(string $token, PreviewInvitation $preview): JsonResponse
    {
        return response()->json(['data' => $preview->handle($token)]);
    }

    public function accept(AcceptInvitationRequest $request, string $token, AcceptInvitation $accept, MeResponse $me): JsonResponse
    {
        $user = $accept->handle(
            $request,
            $token,
            $request->validated('name') === null ? null : (string) $request->validated('name'),
            (string) $request->validated('password'),
        );

        return $me->make($request, $user);
    }
}
