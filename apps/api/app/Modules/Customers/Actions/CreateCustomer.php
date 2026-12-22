<?php

namespace App\Modules\Customers\Actions;

use App\Modules\Audit\Actions\RecordAuditEvent;
use App\Modules\Customers\Documents\DocumentNumber;
use App\Modules\Customers\Models\Customer;
use App\Modules\Customers\Queries\CustomerDetail;
use App\Modules\Customers\Support\CustomerAudit;
use App\Modules\Customers\Support\CustomerFields;
use App\Modules\Tenancy\Idempotency\IdempotentOutcome;
use App\Modules\Tenancy\Idempotency\IdempotentResponse;
use App\Modules\Tenancy\Idempotency\RequestFingerprint;
use App\Modules\Tenancy\Idempotency\RunIdempotently;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Database\UniqueConstraintViolationException;

/**
 * Registers a customer, person or business (US-CUS-01, US-CUS-02, BR-CUS-01 to 06). With an Idempotency-Key a repeated request
 * (double click, a retry after a network failure) answers with the first response instead of making a second customer.
 * The fingerprint of the request holds the blind hash of the document, not the document, so the stored key row carries no CPF.
 * The company is the one of the session and the author the acting user, never anything the body says (BR-SEC-01).
 */
final class CreateCustomer
{
    public function __construct(
        private readonly TenantContext $tenant,
        private readonly CustomerDocuments $documents,
        private readonly CustomerDetail $detail,
        private readonly RunIdempotently $idempotently,
        private readonly RecordAuditEvent $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $data  the validated body
     */
    public function handle(array $data, ?string $idempotencyKey): IdempotentOutcome
    {
        $type = (string) $data['type'];
        $fields = CustomerFields::forCreate($data);
        $document = isset($data['document']) && $data['document'] !== '' ? $this->documents->parse($type, (string) $data['document']) : null;

        try {
            return $this->idempotently->handle(
                'createCustomer',
                $idempotencyKey,
                RequestFingerprint::of([...$fields, 'type' => $type, 'document' => $document['hash'] ?? null]),
                fn (): IdempotentResponse => $this->create($type, $fields, $document),
            );
        } catch (UniqueConstraintViolationException $e) {
            if ($document === null) {
                throw $e;
            }

            // The transaction is already rolled back here: the winner of the race is readable
            throw $this->documents->duplicateOf($document['hash']);
        }
    }

    /**
     * @param  array<string, mixed>  $fields
     * @param  array{document: DocumentNumber, hash: string}|null  $document
     */
    private function create(string $type, array $fields, ?array $document): IdempotentResponse
    {
        if ($document !== null) {
            $this->documents->assertFree($document['hash']);
        }

        $customer = Customer::query()->create([
            ...$fields,
            'type' => $type,
            'document_encrypted' => $document['document']->value ?? null,
            'document_hash' => $document['hash'] ?? null,
            'document_hash_version' => $this->documents->version(),
            'created_by' => $this->tenant->userId(),
        ]);

        $this->audit->handle('customer.created', (string) $customer->getKey(), CustomerAudit::fields(['type' => null], [
            'type' => $type,
            'name' => $fields['name'],
            'trade_name' => $fields['trade_name'] ?? null,
            'document' => $document['hash'] ?? null,
            'email' => $fields['email'] ?? null,
            'phone' => $fields['phone'] ?? null,
            'internal_notes' => $fields['internal_notes'] ?? null,
        ]));

        // A fresh read: the generated search column and the defaults are the database's
        $customer = $customer->refresh();

        return new IdempotentResponse(201, ['data' => $this->detail->of($customer)], 'customer', (string) $customer->getKey());
    }
}
