<?php

namespace App\Modules\Customers\Actions;

use App\Modules\Audit\Actions\RecordAuditEvent;
use App\Modules\Customers\Models\CustomerContact;
use App\Modules\Customers\Queries\CustomerLookup;
use App\Modules\Customers\Support\ContactFields;
use App\Modules\Customers\Support\CustomerAudit;
use Illuminate\Support\Facades\DB;

/**
 * Adds a contact (US-CUS-05, BR-CUS-07). The first contact of the customer is the primary one; a later one becomes primary only
 * if asked, and then the previous primary stops being it, in the same transaction. The customer row is locked, so two requests
 * that both ask for the primary place never meet the unique index.
 */
final class CreateCustomerContact
{
    public function __construct(private readonly CustomerLookup $customers, private readonly RecordAuditEvent $audit) {}

    /**
     * @param  array<string, mixed>  $data  the validated body
     */
    public function handle(string $customerId, array $data): CustomerContact
    {
        $fields = ContactFields::normalize($data);
        ContactFields::assertReachable([...['email' => null, 'phone' => null], ...$fields]);

        return DB::transaction(function () use ($customerId, $data, $fields): CustomerContact {
            $customer = $this->customers->lockActive($customerId);

            $first = ! CustomerContact::query()->where('customer_id', $customer->getKey())->exists();
            $primary = $first || (bool) ($data['is_primary'] ?? false);
            if ($primary) {
                CustomerContact::query()->where('customer_id', $customer->getKey())->where('is_primary', true)->update(['is_primary' => false]);
            }

            $contact = CustomerContact::query()->create([...$fields, 'customer_id' => $customer->getKey(), 'is_primary' => $primary]);
            $this->audit->handle('customer.updated', (string) $customer->getKey(), CustomerAudit::part('contacts', 'created', (string) $contact->getKey(), array_keys($fields)));

            return $contact->refresh();
        });
    }
}
