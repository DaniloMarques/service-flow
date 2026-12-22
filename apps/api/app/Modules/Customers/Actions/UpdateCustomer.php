<?php

namespace App\Modules\Customers\Actions;

use App\Modules\Audit\Actions\RecordAuditEvent;
use App\Modules\Customers\Queries\CustomerDetail;
use App\Modules\Customers\Queries\CustomerLookup;
use App\Modules\Customers\Support\CustomerAudit;
use App\Modules\Customers\Support\CustomerFields;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Edits a customer and its internal notes (US-CUS-04, US-CUS-02). The type is immutable; `document: null` removes the document;
 * an archived customer is not editable (409). The last write wins, as the contract says (no If-Match in the MVP). The audit event
 * lists the fields that moved and, for the personal ones, only that they moved (BR-AUD-04).
 */
final class UpdateCustomer
{
    public function __construct(
        private readonly CustomerLookup $customers,
        private readonly CustomerDetail $detail,
        private readonly CustomerDocuments $documents,
        private readonly RecordAuditEvent $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $data  the validated body (only the fields that were sent)
     * @return array<string, mixed> the detail of the customer after the change
     */
    public function handle(string $customerId, array $data): array
    {
        $hash = null;

        try {
            DB::transaction(function () use ($customerId, $data, &$hash): void {
                $customer = $this->customers->lockActive($customerId);

                $current = $customer->only(['name', 'trade_name', 'email', 'phone', 'internal_notes']);
                $fields = CustomerFields::forUpdate($customer->type, $data, $current);
                $before = [...$current, 'document' => $customer->document_hash];
                $after = [...$current, ...$fields, 'document' => $customer->document_hash];

                if (array_key_exists('document', $data)) {
                    if (is_string($data['document']) && trim($data['document']) !== '') {
                        $parsed = $this->documents->parse($customer->type, $data['document']);
                        $hash = $parsed['hash'];
                        $this->documents->assertFree($hash, (string) $customer->getKey());
                        $fields += [
                            'document_encrypted' => $parsed['document']->value,
                            'document_hash' => $hash,
                            'document_hash_version' => $this->documents->version(),
                        ];
                        $after['document'] = $hash;
                    } else {
                        $fields += ['document_encrypted' => null, 'document_hash' => null];
                        $after['document'] = null;
                    }
                }

                $changes = CustomerAudit::fields($before, $after);
                if ($changes === []) {
                    return;
                }

                $customer->fill($fields)->save();
                $this->audit->handle('customer.updated', (string) $customer->getKey(), $changes);
            });
        } catch (UniqueConstraintViolationException $e) {
            if ($hash === null) {
                throw $e;
            }

            throw $this->documents->duplicateOf($hash);
        }

        return $this->detail->find($customerId);
    }
}
