<?php

namespace App\Modules\Identity\Http\Responses;

use App\Modules\Identity\Auth\MePresenter;
use App\Modules\Identity\Http\SessionActiveCompanyResolver;
use App\Modules\Identity\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** `{"data": Me}` envelope of the contract (MeResponse), for login, signup, me and profile update. */
final class MeResponse
{
    public function __construct(private readonly MePresenter $presenter) {}

    public function make(Request $request, User $user, int $status = 200): JsonResponse
    {
        $companyId = (string) $request->session()->get(SessionActiveCompanyResolver::SESSION_KEY);

        return response()->json(['data' => $this->presenter->present($request, $user, $companyId)], $status);
    }
}
