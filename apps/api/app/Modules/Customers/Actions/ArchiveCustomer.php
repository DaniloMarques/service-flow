<?php

namespace App\Modules\Customers\Actions;

use App\Modules\Audit\Actions\RecordAuditEvent;
use App\Modules\Customers\Contracts\CustomerOrderGuard;
use App\Modules\Customers\Queries\CustomerLookup;
use App\Support\Http\ProblemException;
use Illuminate\Support\Facades\DB;

/**
 * Archives a customer (US-CUS-09, BR-CUS-12): a soft delete, never reversible by the application in the MVP. It is
 * refused with the list of the orders when one is not terminal. The row is locked first, so an order that is being made for
 * the customer at the same time is either counted here or refused there. The document stays in the unique hash (BR-CUS-05).
 */
final class ArchiveCustomer
{
    public function __construct(
        private readonly CustomerLookup $customers,
        private readonly CustomerOrderGuard $orders,
        private readonly RecordAuditEvent $audit,
    ) {}

    public function handle(string $customerId): void
    {
        DB::transaction(function () use ($customerId): void {
            $customer = $this->customers->lock($customerId);
            if ($customer->trashed()) {
                throw new ProblemException('customer_already_archived');
            }

            $blocking = $this->orders->blocking((string) $customer->getKey());
            if ($blocking['total'] > 0) {
                throw new ProblemException('customer_has_open_orders', ['blocking_orders' => $blocking['orders'], 'blocking_orders_total' => $blocking['total']]);
            }

            $customer->delete();
            $this->audit->handle('customer.archived', (string) $customer->getKey());
        });
    }
}
