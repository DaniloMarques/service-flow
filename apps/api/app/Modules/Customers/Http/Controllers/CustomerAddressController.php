<?php

namespace App\Modules\Customers\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Customers\Actions\ArchiveCustomerAddress;
use App\Modules\Customers\Actions\CreateCustomerAddress;
use App\Modules\Customers\Actions\UpdateCustomerAddress;
use App\Modules\Customers\Http\Requests\CreateAddressRequest;
use App\Modules\Customers\Http\Requests\ListPartsRequest;
use App\Modules\Customers\Http\Requests\UpdateAddressRequest;
use App\Modules\Customers\Http\Resources\CustomerPresenter;
use App\Modules\Customers\Queries\CustomerParts;
use App\Support\Http\Listing\PagedResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

class CustomerAddressController extends Controller
{
    public function index(ListPartsRequest $request, string $customerId, CustomerParts $parts): JsonResponse
    {
        return PagedResponse::make($parts->addresses($customerId), $request->pageQuery(), fn ($address): array => CustomerPresenter::address($address), $request);
    }

    public function store(CreateAddressRequest $request, string $customerId, CreateCustomerAddress $create): JsonResponse
    {
        $address = $create->handle($customerId, $request->validated());

        return response()->json(['data' => CustomerPresenter::address($address)], 201)
            ->header('Location', "/api/v1/customers/$customerId/addresses/{$address->getKey()}");
    }

    public function update(UpdateAddressRequest $request, string $customerId, string $addressId, UpdateCustomerAddress $update): JsonResponse
    {
        return response()->json(['data' => CustomerPresenter::address($update->handle($customerId, $addressId, $request->validated()))]);
    }

    public function archive(string $customerId, string $addressId, ArchiveCustomerAddress $archive): Response
    {
        $archive->handle($customerId, $addressId);

        return response()->noContent();
    }
}
