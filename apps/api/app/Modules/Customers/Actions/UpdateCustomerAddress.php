<?php

namespace App\Modules\Customers\Actions;

use App\Modules\Audit\Actions\RecordAuditEvent;
use App\Modules\Customers\Models\CustomerAddress;
use App\Modules\Customers\Queries\CustomerLookup;
use App\Modules\Customers\Queries\CustomerParts;
use App\Modules\Customers\Support\AddressFields;
use App\Modules\Customers\Support\CustomerAudit;
use Illuminate\Support\Facades\DB;

/** Edits an address (US-CUS-06, BR-CUS-08): the change reaches the old orders too, there is no snapshot (accepted limit). */
final class UpdateCustomerAddress
{
    public function __construct(
        private readonly CustomerLookup $customers,
        private readonly CustomerParts $parts,
        private readonly RecordAuditEvent $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $data  the validated body
     */
    public function handle(string $customerId, string $addressId, array $data): CustomerAddress
    {
        $fields = AddressFields::normalize($data, creating: false);

        return DB::transaction(function () use ($customerId, $addressId, $data, $fields): CustomerAddress {
            $customer = $this->customers->lockActive($customerId);
            $address = $this->parts->address((string) $customer->getKey(), $addressId);

            if (array_key_exists('is_primary', $data)) {
                $fields['is_primary'] = (bool) $data['is_primary'];
                if ($fields['is_primary']) {
                    CustomerAddress::query()->where('customer_id', $customer->getKey())->whereKeyNot($address->getKey())->where('is_primary', true)->update(['is_primary' => false]);
                }
            }

            $address->fill($fields)->save();
            $this->audit->handle('customer.updated', (string) $customer->getKey(), CustomerAudit::part('addresses', 'updated', (string) $address->getKey(), array_keys($fields)));

            return $address->refresh();
        });
    }
}
