<?php

namespace App\Modules\Customers\Actions;

use App\Modules\Audit\Actions\RecordAuditEvent;
use App\Modules\Customers\Models\CustomerAsset;
use App\Modules\Customers\Queries\CustomerLookup;
use App\Modules\Customers\Queries\CustomerParts;
use App\Modules\Customers\Support\AssetFields;
use App\Modules\Customers\Support\CustomerAudit;
use App\Support\Http\ProblemException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/** Edits a piece of equipment (US-CUS-07) under the same rules of the serial number and of the address as the creation. */
final class UpdateCustomerAsset
{
    public function __construct(
        private readonly CustomerLookup $customers,
        private readonly CustomerParts $parts,
        private readonly CustomerAssetRules $rules,
        private readonly RecordAuditEvent $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $data  the validated body
     */
    public function handle(string $customerId, string $assetId, array $data): CustomerAsset
    {
        $fields = AssetFields::normalize($data);

        try {
            return DB::transaction(function () use ($customerId, $assetId, $fields): CustomerAsset {
                $customer = $this->customers->lockActive($customerId);
                $asset = $this->parts->asset((string) $customer->getKey(), $assetId);
                $this->rules->check((string) $customer->getKey(), $fields, (string) $asset->getKey());

                $asset->fill($fields)->save();
                $this->audit->handle('customer.updated', (string) $customer->getKey(), CustomerAudit::part('assets', 'updated', (string) $asset->getKey(), array_keys($fields)));

                return $asset->refresh();
            });
        } catch (UniqueConstraintViolationException) {
            throw new ProblemException('asset_serial_duplicate');
        }
    }
}
