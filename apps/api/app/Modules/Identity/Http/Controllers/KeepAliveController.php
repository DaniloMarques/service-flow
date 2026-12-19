<?php

namespace App\Modules\Identity\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Identity\Auth\SessionManager;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * "Continuar conectado": the request itself renews the idle window (the session TTL is refreshed by every
 * authenticated request); this answers with the new instants. The absolute limit is never renewed.
 */
class KeepAliveController extends Controller
{
    public function __invoke(Request $request, SessionManager $sessions): JsonResponse
    {
        return response()->json(['data' => $sessions->info($request)]);
    }
}
