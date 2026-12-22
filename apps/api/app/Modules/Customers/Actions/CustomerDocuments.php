<?php

namespace App\Modules\Customers\Actions;

use App\Modules\Customers\Documents\DocumentHasher;
use App\Modules\Customers\Documents\DocumentNumber;
use App\Modules\Customers\Models\Customer;
use App\Support\Http\ProblemException;
use Illuminate\Validation\ValidationException;

/**
 * What the create and the update of a customer share about the document: validate it for the type, hash it, and answer 409 for a
 * document that another customer of the company already has, archived ones included (BR-CUS-05). The value is never an argument
 * of an exception or a log line.
 */
final class CustomerDocuments
{
    public function __construct(private readonly DocumentHasher $hasher) {}

    /**
     * @return array{document: DocumentNumber, hash: string}
     *
     * @throws ValidationException `document_invalid` or `document_type_mismatch`
     */
    public function parse(string $type, string $raw): array
    {
        $document = DocumentNumber::forCustomerType($type, $raw);

        return ['document' => $document, 'hash' => $this->hasher->hash($document)];
    }

    public function version(): int
    {
        return $this->hasher->version();
    }

    /**
     * @param  string|null  $exceptId  the customer being updated, which may keep its own document
     *
     * @throws ProblemException 409 `customer_document_duplicate` with the id of the other customer
     */
    public function assertFree(string $hash, ?string $exceptId = null): void
    {
        $existing = Customer::withTrashed()->where('document_hash', $hash)->when($exceptId !== null, fn ($q) => $q->whereKeyNot($exceptId))->first();

        if ($existing !== null) {
            throw self::duplicate($existing);
        }
    }

    /** The 409 for the race that the pre-check cannot see: two requests with the same new document at the same instant. */
    public function duplicateOf(string $hash): ProblemException
    {
        $existing = Customer::withTrashed()->where('document_hash', $hash)->first();

        return $existing === null ? new ProblemException('internal_error') : self::duplicate($existing);
    }

    private static function duplicate(Customer $existing): ProblemException
    {
        return new ProblemException('customer_document_duplicate', [
            'existing_customer_id' => (string) $existing->getKey(),
            'existing_archived' => $existing->trashed(),
        ]);
    }
}
