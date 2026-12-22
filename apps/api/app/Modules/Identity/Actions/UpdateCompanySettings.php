<?php

namespace App\Modules\Identity\Actions;

use App\Modules\Audit\Actions\RecordAuditEvent;
use App\Modules\Audit\AuditChanges;
use App\Modules\Tenancy\Models\Company;
use App\Modules\Tenancy\TenantContext;
use App\Support\Http\ProblemException;
use Illuminate\Support\Facades\DB;

/**
 * Edits the settings of the active company (US-TEN-04, BR-TEN-13). Only the fields sent change; `null` clears the two optional
 * ones. The company comes from the session, never from the request. The time zone changes the presentation only (instants stay
 * in UTC). The currency cannot change once a monetary value was recorded (`currency_locked_at`, 409). A change is audited with
 * the old and new values (the phone only as "changed", BR-AUD-04).
 */
final class UpdateCompanySettings
{
    private const AUDITED = ['name', 'phone', 'address', 'locale', 'currency_code', 'timezone'];

    public function __construct(private readonly TenantContext $tenant, private readonly RecordAuditEvent $audit) {}

    /** @param  array<string, mixed>  $changes  validated fields: name, phone, address, locale, currency_code, timezone */
    public function handle(array $changes): Company
    {
        return DB::transaction(function () use ($changes): Company {
            $company = Company::query()->lockForUpdate()->findOrFail($this->tenant->id());

            if (isset($changes['currency_code']) && $changes['currency_code'] !== $company->currency_code && $company->currency_locked_at !== null) {
                throw new ProblemException('currency_locked');
            }

            $before = $company->only(self::AUDITED);
            $company->fill($changes)->save();
            $audited = AuditChanges::between($before, $company->only(self::AUDITED), self::AUDITED);

            if ($audited !== []) {
                $this->audit->handle('company.settings_updated', (string) $company->getKey(), $audited);
            }

            return $company;
        });
    }
}
