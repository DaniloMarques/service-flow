<?php

namespace App\Modules\Identity\Http\Resources;

use App\Modules\Notifications\MailMode;
use App\Modules\Tenancy\Models\Company;
use App\Support\Http\Instant;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Company of the contract. `has_logo` never exposes the storage key; `currency_locked` says the currency can no longer
 * change (BR-TEN-13) and `email_delivery_mode` is `demo` while e-mail has no provider (US-NOT-02).
 *
 * @property-read Company $resource
 */
final class CompanyResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $company = $this->resource;

        return [
            'id' => (string) $company->getKey(),
            'name' => $company->name,
            'locale' => $company->locale,
            'currency_code' => $company->currency_code,
            'timezone' => $company->timezone,
            'has_logo' => $company->logo_storage_key !== null,
            'phone' => $company->phone,
            'address' => $company->address,
            'currency_locked' => $company->currency_locked_at !== null,
            'email_delivery_mode' => MailMode::deliveryMode(),
            'created_at' => Instant::format($company->created_at),
            'updated_at' => Instant::format($company->updated_at),
        ];
    }
}
