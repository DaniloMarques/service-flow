<?php

namespace App\Modules\Reporting\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Identity\Models\User;
use App\Modules\Reporting\Actions\GetDashboard;
use App\Modules\Reporting\Http\Requests\DashboardRequest;
use Illuminate\Http\JsonResponse;

/** `GET /dashboard` (SCR-07): the route asks for `dashboard.view`; the Customer has none (403), the Technician gets his own numbers. */
class DashboardController extends Controller
{
    public function show(DashboardRequest $request, GetDashboard $dashboard): JsonResponse
    {
        $actor = $request->user();
        assert($actor instanceof User);

        return response()->json(['data' => $dashboard->handle($actor, $request->filters())]);
    }
}
