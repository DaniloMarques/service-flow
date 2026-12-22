<?php

namespace App\Modules\Customers\Actions;

use App\Modules\Audit\Actions\RecordAuditEvent;
use App\Modules\Customers\Queries\CustomerLookup;
use App\Modules\Customers\Queries\CustomerParts;
use App\Modules\Customers\Support\CustomerAudit;
use Illuminate\Support\Facades\DB;

/**
 * Archives an address (US-CUS-06, BR-CUS-08, BR-CUS-13): it leaves the selections and the orders that use it stay readable. Archiving
 * the primary one leaves the customer with no primary address until another is marked. No restore in the MVP.
 */
final class ArchiveCustomerAddress
{
    public function __construct(
        private readonly CustomerLookup $customers,
        private readonly CustomerParts $parts,
        private readonly RecordAuditEvent $audit,
    ) {}

    public function handle(string $customerId, string $addressId): void
    {
        DB::transaction(function () use ($customerId, $addressId): void {
            $customer = $this->customers->lockActive($customerId);
            $address = $this->parts->address((string) $customer->getKey(), $addressId);

            $address->forceFill(['is_primary' => false])->save();
            $address->delete();
            $this->audit->handle('customer.updated', (string) $customer->getKey(), CustomerAudit::part('addresses', 'archived', (string) $address->getKey()));
        });
    }
}
