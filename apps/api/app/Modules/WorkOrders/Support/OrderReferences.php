<?php

namespace App\Modules\WorkOrders\Support;

use App\Modules\Catalog\Models\Service;
use App\Modules\Customers\Models\Customer;
use App\Modules\Customers\Models\CustomerAddress;
use App\Modules\Customers\Models\CustomerAsset;
use App\Modules\Customers\Models\CustomerContact;
use App\Modules\Customers\Queries\CustomerLookup;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * What an order points at, checked the way the database cannot: the composite foreign keys already keep every reference inside the company
 * and the contact, address and equipment inside the CUSTOMER of the order (BR-TEN-05, BR-CUS-11), but they do not look at `deleted_at`, so the
 * rule that none of them is archived, and that the service is active, is here. A reference of another company, of another customer, unknown
 * or archived is the same 422 `invalid_reference` on its field: the answer never tells which of those it is (BR-TEN-04).
 *
 * Call it inside the transaction of the order, after the customer is locked in shared mode (`lockCustomer`): the parts of a customer are
 * only changed under the exclusive lock of the customer, so what is read here cannot be archived before the order is committed.
 */
final class OrderReferences
{
    public function __construct(private readonly CustomerLookup $customers) {}

    /** @throws ValidationException 422 `invalid_reference` or `reference_inactive` on `customer_id` */
    public function lockCustomer(string $customerId): Customer
    {
        return $this->customers->lockForOrder($customerId);
    }

    /** @throws ValidationException 422 `invalid_reference` on `address_id` */
    public function address(Customer $customer, string $addressId): CustomerAddress
    {
        return $this->ofCustomer(CustomerAddress::query(), $customer, $addressId, 'address_id');
    }

    /** @throws ValidationException 422 `invalid_reference` on `contact_id` */
    public function contact(Customer $customer, string $contactId): CustomerContact
    {
        return $this->ofCustomer(CustomerContact::query(), $customer, $contactId, 'contact_id');
    }

    /** The contact an order without one gets: the primary contact of the customer, if the customer has contacts (BR-WO-01). */
    public function primaryContact(Customer $customer): ?CustomerContact
    {
        return CustomerContact::query()->where('customer_id', $customer->getKey())->where('is_primary', true)->first();
    }

    /** @throws ValidationException 422 `invalid_reference` on `asset_id` */
    public function asset(Customer $customer, string $assetId): CustomerAsset
    {
        return $this->ofCustomer(CustomerAsset::query(), $customer, $assetId, 'asset_id');
    }

    /**
     * The service of an order that is being made or changed to it, locked in shared mode (the archive and the edition of the service take it
     * exclusively): active and not archived (BR-SVC-03). The name of an archived service stays visible in the orders it already has.
     *
     * @throws ValidationException 422 `invalid_reference` or `reference_inactive` on `service_id`
     */
    public function service(string $serviceId): Service
    {
        $service = Str::isUuid($serviceId) ? Service::withTrashed()->whereKey($serviceId)->sharedLock()->first() : null;

        if ($service === null) {
            throw ValidationException::withMessages(['service_id' => ['invalid_reference']]);
        }

        return $service->trashed() || ! $service->is_active ? throw ValidationException::withMessages(['service_id' => ['reference_inactive']]) : $service;
    }

    /**
     * @template T of Model
     *
     * @param  Builder<T>  $query  the model of the part, with the soft delete scope (an archived part is not found)
     * @return T
     */
    private function ofCustomer(Builder $query, Customer $customer, string $id, string $field): mixed
    {
        $part = Str::isUuid($id) ? $query->where('customer_id', $customer->getKey())->whereKey($id)->first() : null;

        return $part ?? throw ValidationException::withMessages([$field => ['invalid_reference']]);
    }
}
