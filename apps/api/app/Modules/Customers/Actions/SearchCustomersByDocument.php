<?php

namespace App\Modules\Customers\Actions;

use App\Modules\Customers\Documents\DocumentHasher;
use App\Modules\Customers\Documents\DocumentNumber;
use App\Modules\Customers\Models\Customer;
use App\Modules\Customers\Queries\CustomerListing;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

/**
 * The exact search by CPF or CNPJ (US-CUS-08, BR-CUS-04): the blind hash of the document of the company is compared with
 * `document_hash`, archived customers included (they still hold the document, BR-CUS-05). The document is in the body only.
 */
final class SearchCustomersByDocument
{
    public function __construct(private readonly DocumentHasher $hasher, private readonly CustomerListing $listing) {}

    /**
     * @return Builder<Customer> zero or one customer
     *
     * @throws ValidationException `document_invalid`
     */
    public function handle(string $raw): Builder
    {
        $document = DocumentNumber::tryParse($raw) ?? throw ValidationException::withMessages(['document' => ['document_invalid']]);

        return $this->listing->base()->withTrashed()->where('customers.document_hash', $this->hasher->hash($document));
    }
}
