<?php

namespace App\Modules\Customers\Actions;

use App\Modules\Audit\Actions\RecordAuditEvent;
use App\Modules\Customers\Models\CustomerAsset;
use App\Modules\Customers\Queries\CustomerLookup;
use App\Modules\Customers\Support\AssetFields;
use App\Modules\Customers\Support\CustomerAudit;
use App\Support\Http\ProblemException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

/**
 * Adds a piece of equipment to a customer (US-CUS-07, BR-CUS-10). The serial number is unique per customer among the active
 * equipment, whatever its case (409 `asset_serial_duplicate`); the installation address must be an address of the same customer
 * (422 `invalid_reference`, BR-CUS-11, BR-TEN-05).
 */
final class CreateCustomerAsset
{
    public function __construct(
        private readonly CustomerLookup $customers,
        private readonly CustomerAssetRules $rules,
        private readonly RecordAuditEvent $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $data  the validated body
     */
    public function handle(string $customerId, array $data): CustomerAsset
    {
        $fields = AssetFields::normalize($data);

        try {
            return DB::transaction(function () use ($customerId, $fields): CustomerAsset {
                $customer = $this->customers->lockActive($customerId);
                $this->rules->check((string) $customer->getKey(), $fields, null);

                $asset = CustomerAsset::query()->create([...$fields, 'customer_id' => $customer->getKey()]);
                $this->audit->handle('customer.updated', (string) $customer->getKey(), CustomerAudit::part('assets', 'created', (string) $asset->getKey(), array_keys($fields)));

                return $asset->refresh();
            });
        } catch (UniqueConstraintViolationException) {
            throw new ProblemException('asset_serial_duplicate');
        }
    }
}
