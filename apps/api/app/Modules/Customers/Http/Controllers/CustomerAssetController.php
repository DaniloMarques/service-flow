<?php

namespace App\Modules\Customers\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Customers\Actions\ArchiveCustomerAsset;
use App\Modules\Customers\Actions\CreateCustomerAsset;
use App\Modules\Customers\Actions\UpdateCustomerAsset;
use App\Modules\Customers\Http\Requests\CreateAssetRequest;
use App\Modules\Customers\Http\Requests\ListPartsRequest;
use App\Modules\Customers\Http\Requests\UpdateAssetRequest;
use App\Modules\Customers\Http\Resources\CustomerPresenter;
use App\Modules\Customers\Queries\CustomerParts;
use App\Support\Http\Listing\PagedResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

class CustomerAssetController extends Controller
{
    public function index(ListPartsRequest $request, string $customerId, CustomerParts $parts): JsonResponse
    {
        return PagedResponse::make($parts->assets($customerId), $request->pageQuery(), fn ($asset): array => CustomerPresenter::asset($asset), $request);
    }

    public function store(CreateAssetRequest $request, string $customerId, CreateCustomerAsset $create): JsonResponse
    {
        $asset = $create->handle($customerId, $request->validated());

        return response()->json(['data' => CustomerPresenter::asset($asset)], 201)
            ->header('Location', "/api/v1/customers/$customerId/assets/{$asset->getKey()}");
    }

    public function update(UpdateAssetRequest $request, string $customerId, string $assetId, UpdateCustomerAsset $update): JsonResponse
    {
        return response()->json(['data' => CustomerPresenter::asset($update->handle($customerId, $assetId, $request->validated()))]);
    }

    public function archive(string $customerId, string $assetId, ArchiveCustomerAsset $archive): Response
    {
        $archive->handle($customerId, $assetId);

        return response()->noContent();
    }
}
