<?php

namespace App\Http\Controllers;

use App\Support\Health\ReadinessChecker;
use App\Support\Http\Problem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class HealthController extends Controller
{
    /** Process is alive. Never touches a dependency. */
    public function live(): JsonResponse
    {
        return $this->noStore(response()->json(['data' => ['status' => 'ok']]));
    }

    /** Dependencies are reachable: 200, or 503 as Problem Details. */
    public function ready(Request $request, ReadinessChecker $checker): JsonResponse
    {
        $results = $checker->check();

        if (in_array(false, $results, true)) {
            return $this->noStore(Problem::for($request, 'service_unavailable', detail: 'Uma dependência necessária está indisponível no momento.'));
        }

        $checks = array_map(fn (): string => 'ok', $results);

        return $this->noStore(response()->json(['data' => ['status' => 'ok', 'checks' => $checks]]));
    }

    private function noStore(JsonResponse $response): JsonResponse
    {
        return $response->header('Cache-Control', 'no-store');
    }
}
