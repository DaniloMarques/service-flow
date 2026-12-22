<?php

namespace App\Modules\Customers\Queries;

use App\Modules\Customers\Models\CustomerAddress;
use App\Modules\Customers\Models\CustomerAsset;
use App\Modules\Customers\Models\CustomerContact;
use App\Support\Http\ProblemException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * A contact, address or piece of equipment of one customer: found by its id AND its customer, so the id of a part of another
 * customer or company is a 404 (US-CUS-05, BR-TEN-04), and an archived part is not found either.
 */
final class CustomerParts
{
    public function __construct(private readonly CustomerLookup $customers) {}

    /**
     * The active contacts of a customer, the primary one first (SCR-15). An archived customer is still readable.
     *
     * @return Builder<CustomerContact>
     *
     * @throws ProblemException 404 when the customer is not of this company
     */
    public function contacts(string $customerId): Builder
    {
        return CustomerContact::query()->where('customer_id', $this->customers->find($customerId)->getKey())->orderByDesc('is_primary')->orderBy('name')->orderBy('id');
    }

    /**
     * @return Builder<CustomerAddress>
     *
     * @throws ProblemException 404
     */
    public function addresses(string $customerId): Builder
    {
        return CustomerAddress::query()->where('customer_id', $this->customers->find($customerId)->getKey())->orderByDesc('is_primary')->orderBy('label')->orderBy('id');
    }

    /**
     * @return Builder<CustomerAsset>
     *
     * @throws ProblemException 404
     */
    public function assets(string $customerId): Builder
    {
        return CustomerAsset::query()->where('customer_id', $this->customers->find($customerId)->getKey())->orderBy('asset_type')->orderBy('id');
    }

    public function contact(string $customerId, string $id): CustomerContact
    {
        return $this->find(CustomerContact::query(), $customerId, $id);
    }

    public function address(string $customerId, string $id): CustomerAddress
    {
        return $this->find(CustomerAddress::query(), $customerId, $id);
    }

    public function asset(string $customerId, string $id): CustomerAsset
    {
        return $this->find(CustomerAsset::query(), $customerId, $id);
    }

    /**
     * @template T of Model
     *
     * @param  Builder<T>  $query
     * @return T
     */
    private function find(Builder $query, string $customerId, string $id): Model
    {
        if (! Str::isUuid($id)) {
            throw new ProblemException('not_found');
        }

        return $query->where('customer_id', $customerId)->whereKey($id)->first() ?? throw new ProblemException('not_found');
    }
}
