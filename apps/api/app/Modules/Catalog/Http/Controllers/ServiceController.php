<?php

namespace App\Modules\Catalog\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Catalog\Actions\ArchiveService;
use App\Modules\Catalog\Actions\CreateService;
use App\Modules\Catalog\Actions\UpdateService;
use App\Modules\Catalog\Http\Requests\CreateServiceRequest;
use App\Modules\Catalog\Http\Requests\ListServicesRequest;
use App\Modules\Catalog\Http\Requests\UpdateServiceRequest;
use App\Modules\Catalog\Http\Resources\CatalogPresenter;
use App\Modules\Catalog\Queries\CatalogLookup;
use App\Modules\Catalog\Queries\ServiceListing;
use App\Support\Http\Listing\PagedResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

class ServiceController extends Controller
{
    public function index(ListServicesRequest $request, ServiceListing $listing): JsonResponse
    {
        $page = $request->pageQuery();
        $withPrice = Gate::allows('finance.view');

        return PagedResponse::make($listing->filtered($request->filters(), $page), $page, fn ($service): array => CatalogPresenter::service($service, $withPrice), $request);
    }

    public function store(CreateServiceRequest $request, CreateService $create): JsonResponse
    {
        $service = $create->handle($request->validated());

        return response()->json(['data' => CatalogPresenter::service($service, Gate::allows('finance.view'))], 201)
            ->header('Location', '/api/v1/services/'.$service->getKey());
    }

    public function show(Request $request, string $serviceId, CatalogLookup $catalog): JsonResponse
    {
        $service = $catalog->service($serviceId);
        $gate = Gate::forUser($request->user());
        $gate->authorize('view', $service);

        return response()->json(['data' => CatalogPresenter::service($service, $gate->allows('viewPrice', $service))]);
    }

    public function update(UpdateServiceRequest $request, string $serviceId, CatalogLookup $catalog, UpdateService $update): JsonResponse
    {
        Gate::forUser($request->user())->authorize('manage', $catalog->service($serviceId));
        $service = $update->handle($serviceId, $request->validated());

        return response()->json(['data' => CatalogPresenter::service($service, Gate::allows('finance.view'))]);
    }

    public function archive(Request $request, string $serviceId, CatalogLookup $catalog, ArchiveService $archive): Response
    {
        Gate::forUser($request->user())->authorize('manage', $catalog->service($serviceId));
        $archive->handle($serviceId);

        return response()->noContent();
    }
}
