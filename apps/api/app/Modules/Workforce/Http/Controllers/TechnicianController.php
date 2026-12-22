<?php

namespace App\Modules\Workforce\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Identity\Models\User;
use App\Modules\Workforce\Actions\ArchiveTechnician;
use App\Modules\Workforce\Actions\CreateTechnician;
use App\Modules\Workforce\Actions\DeactivateTechnician;
use App\Modules\Workforce\Actions\ReactivateTechnician;
use App\Modules\Workforce\Actions\UpdateTechnician;
use App\Modules\Workforce\Contracts\TechnicianOrderGuard;
use App\Modules\Workforce\Http\Requests\CreateTechnicianRequest;
use App\Modules\Workforce\Http\Requests\ListTechniciansRequest;
use App\Modules\Workforce\Http\Requests\UpdateTechnicianRequest;
use App\Modules\Workforce\Http\Resources\TechnicianPresenter;
use App\Modules\Workforce\Queries\TechnicianListing;
use App\Modules\Workforce\Queries\TechnicianLookup;
use App\Support\Http\Listing\PagedResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

class TechnicianController extends Controller
{
    public function index(ListTechniciansRequest $request, TechnicianListing $listing, TechnicianOrderGuard $orders): JsonResponse
    {
        $page = $request->pageQuery();
        /** @var array<string, int> $counts technician id => active orders, filled once for the page */
        $counts = [];

        return PagedResponse::make(
            $listing->filtered($request->filters(), $page, $this->actor($request)),
            $page,
            function ($technician) use (&$counts): array {
                return TechnicianPresenter::technician($technician, $counts[(string) $technician->getKey()] ?? 0);
            },
            $request,
            function (array $rows) use ($orders, &$counts): void {
                $counts = $orders->activeCounts(array_map(fn ($technician): string => (string) $technician->getKey(), $rows));
            },
        );
    }

    public function store(CreateTechnicianRequest $request, CreateTechnician $create, TechnicianOrderGuard $orders): JsonResponse
    {
        $technician = $create->handle($request->validated());

        return $this->present($technician, $orders, 201)->header('Location', '/api/v1/technicians/'.$technician->getKey());
    }

    public function show(Request $request, string $technicianId, TechnicianLookup $technicians, TechnicianOrderGuard $orders): JsonResponse
    {
        $actor = $this->actor($request);
        $technician = $technicians->find($technicianId, $actor);
        Gate::forUser($actor)->authorize('view', $technician);

        return $this->present($technician, $orders);
    }

    public function update(UpdateTechnicianRequest $request, string $technicianId, TechnicianLookup $technicians, UpdateTechnician $update, TechnicianOrderGuard $orders): JsonResponse
    {
        Gate::forUser($this->actor($request))->authorize('manage', $technicians->get($technicianId));

        return $this->present($update->handle($technicianId, $request->validated()), $orders);
    }

    public function archive(Request $request, string $technicianId, TechnicianLookup $technicians, ArchiveTechnician $archive): Response
    {
        $actor = $this->actor($request);
        Gate::forUser($actor)->authorize('manage', $technicians->get($technicianId));
        $archive->handle($actor, $technicianId);

        return response()->noContent();
    }

    public function deactivate(Request $request, string $technicianId, TechnicianLookup $technicians, DeactivateTechnician $deactivate, TechnicianOrderGuard $orders): JsonResponse
    {
        $actor = $this->actor($request);
        Gate::forUser($actor)->authorize('manage', $technicians->get($technicianId));

        return $this->present($deactivate->handle($actor, $technicianId), $orders);
    }

    public function reactivate(Request $request, string $technicianId, TechnicianLookup $technicians, ReactivateTechnician $reactivate, TechnicianOrderGuard $orders): JsonResponse
    {
        $actor = $this->actor($request);
        Gate::forUser($actor)->authorize('manage', $technicians->get($technicianId));

        return $this->present($reactivate->handle($actor, $technicianId), $orders);
    }

    private function present(mixed $technician, TechnicianOrderGuard $orders, int $status = 200): JsonResponse
    {
        $id = (string) $technician->getKey();

        return response()->json(['data' => TechnicianPresenter::technician($technician, $orders->activeCounts([$id])[$id] ?? 0)], $status);
    }

    private function actor(Request $request): User
    {
        $user = $request->user();
        assert($user instanceof User);

        return $user;
    }
}
