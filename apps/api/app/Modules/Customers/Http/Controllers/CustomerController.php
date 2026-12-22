<?php

namespace App\Modules\Customers\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Customers\Actions\ArchiveCustomer;
use App\Modules\Customers\Actions\CreateCustomer;
use App\Modules\Customers\Actions\UpdateCustomer;
use App\Modules\Customers\Contracts\CustomerOrderGuard;
use App\Modules\Customers\Http\Requests\CreateCustomerRequest;
use App\Modules\Customers\Http\Requests\ListCustomersRequest;
use App\Modules\Customers\Http\Requests\UpdateCustomerRequest;
use App\Modules\Customers\Http\Resources\CustomerPresenter;
use App\Modules\Customers\Queries\CustomerDetail;
use App\Modules\Customers\Queries\CustomerListing;
use App\Modules\Customers\Queries\CustomerLookup;
use App\Modules\Tenancy\Idempotency\IdempotencyKeyHeader;
use App\Support\Http\Listing\PagedResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Gate;

class CustomerController extends Controller
{
    public function index(ListCustomersRequest $request, CustomerListing $listing, CustomerOrderGuard $orders): JsonResponse
    {
        $page = $request->pageQuery();
        /** @var array<string, int> $counts customer id => active orders, filled once for the page */
        $counts = [];

        return PagedResponse::make(
            $listing->filtered($request->filters(), $page),
            $page,
            function ($customer) use (&$counts): array {
                // by reference: `$counts` is filled by the callback below, after this closure is made
                return CustomerPresenter::summary($customer, $counts[(string) $customer->getKey()] ?? 0);
            },
            $request,
            function (array $rows) use ($orders, &$counts): void {
                $counts = $orders->activeCounts(array_map(fn ($customer): string => (string) $customer->getKey(), $rows));
            },
        );
    }

    public function store(CreateCustomerRequest $request, CreateCustomer $create): JsonResponse
    {
        $outcome = $create->handle($request->validated(), IdempotencyKeyHeader::from($request, required: false));

        $response = response()->json($outcome->body, $outcome->status)
            ->header('Location', '/api/v1/customers/'.$outcome->body['data']['id']);

        return $outcome->replayed ? $response->header('Idempotency-Replayed', 'true') : $response;
    }

    public function show(Request $request, string $customerId, CustomerLookup $customers, CustomerDetail $detail): JsonResponse
    {
        $customer = $customers->find($customerId);
        Gate::forUser($request->user())->authorize('view', $customer);

        return response()->json(['data' => $detail->of($customer)]);
    }

    public function update(UpdateCustomerRequest $request, string $customerId, UpdateCustomer $update): JsonResponse
    {
        return response()->json(['data' => $update->handle($customerId, $request->validated())]);
    }

    public function archive(Request $request, string $customerId, CustomerLookup $customers, ArchiveCustomer $archive): Response
    {
        Gate::forUser($request->user())->authorize('archive', $customers->find($customerId));
        $archive->handle($customerId);

        return response()->noContent();
    }
}
