<?php

namespace App\Modules\Customers\Actions;

use App\Modules\Customers\Models\CustomerAddress;
use App\Modules\Customers\Models\CustomerAsset;
use App\Support\Http\ProblemException;
use Illuminate\Validation\ValidationException;

/** What creating and editing equipment share: the serial number of the customer and the installation address (BR-CUS-10, BR-CUS-11). */
final class CustomerAssetRules
{
    /**
     * @param  array<string, mixed>  $fields  the fields that are being written
     * @param  string|null  $exceptId  the equipment being edited, which may keep its serial number
     *
     * @throws ProblemException 409 `asset_serial_duplicate`
     * @throws ValidationException 422 `invalid_reference` on `installation_address_id`
     */
    public function check(string $customerId, array $fields, ?string $exceptId): void
    {
        if (isset($fields['serial_number'])) {
            $duplicate = CustomerAsset::query()
                ->where('customer_id', $customerId)
                ->whereRaw('lower(serial_number) = lower(?)', [(string) $fields['serial_number']])
                ->when($exceptId !== null, fn ($query) => $query->whereKeyNot($exceptId))
                ->exists();

            if ($duplicate) {
                throw new ProblemException('asset_serial_duplicate');
            }
        }

        if (isset($fields['installation_address_id']) && ! CustomerAddress::query()->where('customer_id', $customerId)->whereKey($fields['installation_address_id'])->exists()) {
            throw ValidationException::withMessages(['installation_address_id' => ['invalid_reference']]);
        }
    }
}
