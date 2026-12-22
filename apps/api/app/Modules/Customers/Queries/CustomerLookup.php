<?php

namespace App\Modules\Customers\Queries;

use App\Modules\Customers\Models\Customer;
use App\Support\Http\ProblemException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Finds a customer of the active company (the tenant scope fixes the company, so another company's id is a plain 404, BR-TEN-04).
 * An archived customer is still readable (BR-CUS-12) but cannot be changed (409 `customer_archived`).
 */
final class CustomerLookup
{
    /** @throws ProblemException 404 when the id is malformed, unknown, or of another company */
    public function find(string $customerId): Customer
    {
        return $this->load($customerId, lock: false);
    }

    /**
     * Locks the row of a customer in any state (inside a transaction).
     *
     * @throws ProblemException 404
     */
    public function lock(string $customerId): Customer
    {
        return $this->load($customerId, lock: true);
    }

    /**
     * Locks the row of an active customer: call it inside the transaction of the change, so that two changes of the same customer
     * (the primary contact, a serial number, an archive) run one after the other.
     *
     * @throws ProblemException 404 when it does not exist, 409 when it is archived
     */
    public function lockActive(string $customerId): Customer
    {
        $customer = $this->lock($customerId);

        return $customer->trashed() ? throw new ProblemException('customer_archived') : $customer;
    }

    /**
     * Locks the row of the customer of an order IN SHARED MODE, inside the transaction that creates or changes the order: many orders of the
     * same customer go on together, but the archive of the customer (`FOR UPDATE`), and every change of its contacts, addresses and equipment
     * (which lock the customer the same way), wait for the order and the other way round. So an order is either counted by the archive
     * or refused here with the customer already archived, and a part that the order points at cannot be archived while it is being made
     * (the global lock order: customer, then order, then link, then profile). Unlike `lockActive`, a customer that cannot take the order is a 422 on
     * the field of the body (BR-CUS-12, BR-TEN-05), not a 409: the request referred to something that cannot be used.
     *
     * @throws ValidationException 422 `invalid_reference` (unknown or of another company) or `reference_inactive` (archived), on `$field`
     */
    public function lockForOrder(string $customerId, string $field = 'customer_id'): Customer
    {
        $customer = Str::isUuid($customerId) ? Customer::withTrashed()->whereKey($customerId)->sharedLock()->first() : null;

        if ($customer === null) {
            throw ValidationException::withMessages([$field => ['invalid_reference']]);
        }

        return $customer->trashed() ? throw ValidationException::withMessages([$field => ['reference_inactive']]) : $customer;
    }

    private function load(string $customerId, bool $lock): Customer
    {
        if (! Str::isUuid($customerId)) {
            throw new ProblemException('not_found');
        }

        $query = Customer::withTrashed()->whereKey($customerId);

        return ($lock ? $query->lockForUpdate() : $query)->first() ?? throw new ProblemException('not_found');
    }
}
