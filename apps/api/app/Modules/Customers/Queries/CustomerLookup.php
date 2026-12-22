<?php

namespace App\Modules\Customers\Queries;

use App\Modules\Customers\Models\Customer;
use App\Support\Http\ProblemException;
use Illuminate\Support\Str;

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

    private function load(string $customerId, bool $lock): Customer
    {
        if (! Str::isUuid($customerId)) {
            throw new ProblemException('not_found');
        }

        $query = Customer::withTrashed()->whereKey($customerId);

        return ($lock ? $query->lockForUpdate() : $query)->first() ?? throw new ProblemException('not_found');
    }
}
