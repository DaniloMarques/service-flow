<?php

namespace App\Modules\Customers\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Customers\Actions\CreateCustomerContact;
use App\Modules\Customers\Actions\DeleteCustomerContact;
use App\Modules\Customers\Actions\UpdateCustomerContact;
use App\Modules\Customers\Http\Requests\CreateContactRequest;
use App\Modules\Customers\Http\Requests\DeleteContactRequest;
use App\Modules\Customers\Http\Requests\ListPartsRequest;
use App\Modules\Customers\Http\Requests\UpdateContactRequest;
use App\Modules\Customers\Http\Resources\CustomerPresenter;
use App\Modules\Customers\Queries\CustomerParts;
use App\Support\Http\Listing\PagedResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Response;

class CustomerContactController extends Controller
{
    public function index(ListPartsRequest $request, string $customerId, CustomerParts $parts): JsonResponse
    {
        return PagedResponse::make(
            $parts->contacts($customerId),
            $request->pageQuery(),
            fn ($contact): array => CustomerPresenter::contact($contact),
            $request,
        );
    }

    public function store(CreateContactRequest $request, string $customerId, CreateCustomerContact $create): JsonResponse
    {
        $contact = $create->handle($customerId, $request->validated());

        return response()->json(['data' => CustomerPresenter::contact($contact)], 201)
            ->header('Location', "/api/v1/customers/$customerId/contacts/{$contact->getKey()}");
    }

    public function update(UpdateContactRequest $request, string $customerId, string $contactId, UpdateCustomerContact $update): JsonResponse
    {
        return response()->json(['data' => CustomerPresenter::contact($update->handle($customerId, $contactId, $request->validated()))]);
    }

    public function destroy(DeleteContactRequest $request, string $customerId, string $contactId, DeleteCustomerContact $delete): Response
    {
        $newPrimary = $request->validated('new_primary_contact_id');
        $delete->handle($customerId, $contactId, is_string($newPrimary) ? $newPrimary : null);

        return response()->noContent();
    }
}
