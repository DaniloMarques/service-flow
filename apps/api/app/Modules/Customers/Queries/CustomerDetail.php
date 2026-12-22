<?php

namespace App\Modules\Customers\Queries;

use App\Modules\Customers\Contracts\CustomerOrderGuard;
use App\Modules\Customers\Http\Resources\CustomerPresenter;
use App\Modules\Customers\Models\Customer;

/** The detail of a customer as the contract writes it: the customer, its active contacts, addresses and equipment, and its active orders. */
final class CustomerDetail
{
    public function __construct(private readonly CustomerLookup $customers, private readonly CustomerOrderGuard $orders) {}

    /** @return array<string, mixed> @throws \App\Support\Http\ProblemException 404 */
    public function find(string $customerId): array
    {
        return $this->of($this->customers->find($customerId));
    }

    /** @return array<string, mixed> */
    public function of(Customer $customer): array
    {
        $customer->load(['contacts', 'addresses', 'assets']);
        $id = (string) $customer->getKey();

        return CustomerPresenter::detail($customer, $this->orders->activeCounts([$id])[$id] ?? 0);
    }
}
