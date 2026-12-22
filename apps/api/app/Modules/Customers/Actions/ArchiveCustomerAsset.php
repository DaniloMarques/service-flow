<?php

namespace App\Modules\Customers\Actions;

use App\Modules\Audit\Actions\RecordAuditEvent;
use App\Modules\Customers\Queries\CustomerLookup;
use App\Modules\Customers\Queries\CustomerParts;
use App\Modules\Customers\Support\CustomerAudit;
use Illuminate\Support\Facades\DB;

/** Archives a piece of equipment (US-CUS-07, BR-CUS-13): its serial number can be used again; orders that point at it stay readable. */
final class ArchiveCustomerAsset
{
    public function __construct(
        private readonly CustomerLookup $customers,
        private readonly CustomerParts $parts,
        private readonly RecordAuditEvent $audit,
    ) {}

    public function handle(string $customerId, string $assetId): void
    {
        DB::transaction(function () use ($customerId, $assetId): void {
            $customer = $this->customers->lockActive($customerId);
            $asset = $this->parts->asset((string) $customer->getKey(), $assetId);

            $asset->delete();
            $this->audit->handle('customer.updated', (string) $customer->getKey(), CustomerAudit::part('assets', 'archived', (string) $asset->getKey()));
        });
    }
}
