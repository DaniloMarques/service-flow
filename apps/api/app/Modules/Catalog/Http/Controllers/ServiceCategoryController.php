<?php

namespace App\Modules\Catalog\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Catalog\Actions\ArchiveServiceCategory;
use App\Modules\Catalog\Actions\CreateServiceCategory;
use App\Modules\Catalog\Actions\UpdateServiceCategory;
use App\Modules\Catalog\Http\Requests\CreateServiceCategoryRequest;
use App\Modules\Catalog\Http\Requests\ListServiceCategoriesRequest;
use App\Modules\Catalog\Http\Requests\UpdateServiceCategoryRequest;
use App\Modules\Catalog\Http\Resources\CatalogPresenter;
use App\Modules\Catalog\Queries\CatalogLookup;
use App\Modules\Catalog\Queries\ServiceCategoryListing;
use App\Support\Http\Listing\PagedResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

class ServiceCategoryController extends Controller
{
    public function index(ListServiceCategoriesRequest $request, ServiceCategoryListing $listing): JsonResponse
    {
        $page = $request->pageQuery();

        return PagedResponse::make($listing->filtered($request->filters(), $page), $page, fn ($category): array => CatalogPresenter::category($category), $request);
    }

    public function store(CreateServiceCategoryRequest $request, CreateServiceCategory $create, ServiceCategoryListing $listing): JsonResponse
    {
        $category = $listing->one((string) $create->handle($request->validated())->getKey());

        return response()->json(['data' => CatalogPresenter::category($category)], 201)
            ->header('Location', '/api/v1/service-categories/'.$category->getKey());
    }

    public function update(UpdateServiceCategoryRequest $request, string $categoryId, CatalogLookup $catalog, UpdateServiceCategory $update, ServiceCategoryListing $listing): JsonResponse
    {
        Gate::forUser($request->user())->authorize('manage', $catalog->category($categoryId));
        $update->handle($categoryId, $request->validated());

        return response()->json(['data' => CatalogPresenter::category($listing->one($categoryId))]);
    }

    public function archive(Request $request, string $categoryId, CatalogLookup $catalog, ArchiveServiceCategory $archive): Response
    {
        Gate::forUser($request->user())->authorize('manage', $catalog->category($categoryId));
        $archive->handle($categoryId);

        return response()->noContent();
    }
}
