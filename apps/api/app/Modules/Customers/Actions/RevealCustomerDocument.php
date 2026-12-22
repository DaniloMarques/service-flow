<?php

namespace App\Modules\Customers\Actions;

use App\Modules\Customers\Documents\DocumentNumber;
use App\Modules\Customers\Queries\CustomerLookup;
use App\Support\Http\ProblemException;

/**
 * The document of a customer in the clear (US-CUS-03, BR-CUS-09, BR-PER-12). The permission (`customers.view_sensitive`) is the
 * route's and the policy's. The MVP records no audit event for a reveal (risk accepted until a future version); the response is
 * never cached and the value is returned, never logged.
 */
final class RevealCustomerDocument
{
    public function __construct(private readonly CustomerLookup $customers) {}

    /** @throws ProblemException 404 when the customer is not found or has no document (`document_not_found`) */
    public function handle(string $customerId): DocumentNumber
    {
        return $this->customers->find($customerId)->document() ?? throw new ProblemException('document_not_found');
    }
}
