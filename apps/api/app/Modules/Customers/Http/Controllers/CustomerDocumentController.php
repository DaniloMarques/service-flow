<?php

namespace App\Modules\Customers\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Customers\Actions\RevealCustomerDocument;
use App\Modules\Customers\Actions\SearchCustomersByDocument;
use App\Modules\Customers\Contracts\CustomerOrderGuard;
use App\Modules\Customers\Http\Requests\SearchByDocumentRequest;
use App\Modules\Customers\Http\Resources\CustomerPresenter;
use App\Modules\Customers\Queries\CustomerLookup;
use App\Support\Http\Listing\PagedResponse;
use App\Support\Http\Listing\PageQuery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

/** The two routes that carry a CPF or CNPJ: the exact search (in the body) and the reveal (a POST, never cached). */
class CustomerDocumentController extends Controller
{
    public function search(SearchByDocumentRequest $request, SearchCustomersByDocument $search, CustomerOrderGuard $orders): JsonResponse
    {
        /** @var array<string, int> $counts */
        $counts = [];

        return PagedResponse::make(
            $search->handle((string) $request->validated('document')),
            new PageQuery(page: 1, perPage: 25, sorts: []),
            function ($customer) use (&$counts): array {
                // by reference: `$counts` is filled by the callback below, after this closure is made
                return CustomerPresenter::summary($customer, $counts[(string) $customer->getKey()] ?? 0);
            },
            $request,
            function (array $rows) use ($orders, &$counts): void {
                $counts = $orders->activeCounts(array_map(fn ($customer): string => (string) $customer->getKey(), $rows));
            },
        )->header('Cache-Control', 'no-store');
    }

    public function reveal(Request $request, string $customerId, CustomerLookup $customers, RevealCustomerDocument $reveal): JsonResponse
    {
        Gate::forUser($request->user())->authorize('revealDocument', $customers->find($customerId));
        $document = $reveal->handle($customerId);

        return response()->json(['data' => ['document' => $document->value, 'document_formatted' => $document->formatted()]])
            ->header('Cache-Control', 'no-store');
    }
}
