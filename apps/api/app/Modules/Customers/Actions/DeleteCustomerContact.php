<?php

namespace App\Modules\Customers\Actions;

use App\Modules\Audit\Actions\RecordAuditEvent;
use App\Modules\Customers\Models\CustomerContact;
use App\Modules\Customers\Queries\CustomerLookup;
use App\Modules\Customers\Queries\CustomerParts;
use App\Modules\Customers\Support\CustomerAudit;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Removes a contact (US-CUS-05, BR-CUS-07): always an archive, because an order may point at the contact (BR-CUS-13). Removing
 * the primary contact while others remain needs the one that takes its place (`primary_replacement_required`); the only contact
 * may go, and the customer is left with no contacts.
 */
final class DeleteCustomerContact
{
    public function __construct(
        private readonly CustomerLookup $customers,
        private readonly CustomerParts $parts,
        private readonly RecordAuditEvent $audit,
    ) {}

    public function handle(string $customerId, string $contactId, ?string $newPrimaryId): void
    {
        DB::transaction(function () use ($customerId, $contactId, $newPrimaryId): void {
            $customer = $this->customers->lockActive($customerId);
            $contact = $this->parts->contact((string) $customer->getKey(), $contactId);

            if ($contact->is_primary) {
                $others = CustomerContact::query()->where('customer_id', $customer->getKey())->whereKeyNot($contact->getKey())->pluck('id');

                if ($others->isNotEmpty()) {
                    if ($newPrimaryId === null) {
                        throw ValidationException::withMessages(['new_primary_contact_id' => ['primary_replacement_required']]);
                    }
                    if (! $others->contains(strtolower($newPrimaryId))) {
                        throw ValidationException::withMessages(['new_primary_contact_id' => ['invalid_reference']]);
                    }
                    $contact->forceFill(['is_primary' => false])->save();
                    CustomerContact::query()->whereKey($newPrimaryId)->update(['is_primary' => true]);
                }
            }

            $contact->forceFill(['is_primary' => false])->save();
            $contact->delete();
            $this->audit->handle('customer.updated', (string) $customer->getKey(), CustomerAudit::part('contacts', 'removed', (string) $contact->getKey()));
        });
    }
}
