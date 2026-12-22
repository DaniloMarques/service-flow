<?php

namespace App\Modules\Customers\Actions;

use App\Modules\Audit\Actions\RecordAuditEvent;
use App\Modules\Customers\Models\CustomerAddress;
use App\Modules\Customers\Queries\CustomerLookup;
use App\Modules\Customers\Support\AddressFields;
use App\Modules\Customers\Support\CustomerAudit;
use Illuminate\Support\Facades\DB;

/** Adds an address (US-CUS-06, BR-CUS-08). At most one is primary: marking this one unmarks the other, in the same transaction. */
final class CreateCustomerAddress
{
    public function __construct(private readonly CustomerLookup $customers, private readonly RecordAuditEvent $audit) {}

    /**
     * @param  array<string, mixed>  $data  the validated body
     */
    public function handle(string $customerId, array $data): CustomerAddress
    {
        $fields = AddressFields::normalize($data, creating: true);

        return DB::transaction(function () use ($customerId, $data, $fields): CustomerAddress {
            $customer = $this->customers->lockActive($customerId);

            $primary = (bool) ($data['is_primary'] ?? false);
            if ($primary) {
                CustomerAddress::query()->where('customer_id', $customer->getKey())->where('is_primary', true)->update(['is_primary' => false]);
            }

            $address = CustomerAddress::query()->create([...$fields, 'customer_id' => $customer->getKey(), 'is_primary' => $primary]);
            $this->audit->handle('customer.updated', (string) $customer->getKey(), CustomerAudit::part('addresses', 'created', (string) $address->getKey(), array_keys($fields)));

            return $address->refresh();
        });
    }
}
