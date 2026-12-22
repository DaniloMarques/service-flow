<?php

namespace App\Modules\Customers\Actions;

use App\Modules\Audit\Actions\RecordAuditEvent;
use App\Modules\Customers\Models\CustomerContact;
use App\Modules\Customers\Queries\CustomerLookup;
use App\Modules\Customers\Queries\CustomerParts;
use App\Modules\Customers\Support\ContactFields;
use App\Modules\Customers\Support\CustomerAudit;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Edits a contact or changes the primary one (US-CUS-05, BR-CUS-07): `is_primary: true` moves the place, `is_primary: false` on the
 * primary contact is refused (`primary_required`), because with contacts there is always exactly one primary.
 */
final class UpdateCustomerContact
{
    public function __construct(
        private readonly CustomerLookup $customers,
        private readonly CustomerParts $parts,
        private readonly RecordAuditEvent $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $data  the validated body
     */
    public function handle(string $customerId, string $contactId, array $data): CustomerContact
    {
        $fields = ContactFields::normalize($data);

        return DB::transaction(function () use ($customerId, $contactId, $data, $fields): CustomerContact {
            $customer = $this->customers->lockActive($customerId);
            $contact = $this->parts->contact((string) $customer->getKey(), $contactId);

            ContactFields::assertReachable([...$contact->only(['email', 'phone']), ...$fields]);

            if (array_key_exists('is_primary', $data)) {
                if ((bool) $data['is_primary']) {
                    CustomerContact::query()->where('customer_id', $customer->getKey())->whereKeyNot($contact->getKey())->where('is_primary', true)->update(['is_primary' => false]);
                    $fields['is_primary'] = true;
                } elseif ($contact->is_primary) {
                    throw ValidationException::withMessages(['is_primary' => ['primary_required']]);
                }
            }

            $contact->fill($fields)->save();
            $this->audit->handle('customer.updated', (string) $customer->getKey(), CustomerAudit::part('contacts', 'updated', (string) $contact->getKey(), array_keys($fields)));

            return $contact->refresh();
        });
    }
}
