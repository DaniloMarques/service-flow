<?php

namespace App\Modules\Identity\Actions;

use App\Modules\Audit\Actions\RecordAuditEvent;
use App\Modules\Files\Branding\LogoUploads;
use App\Modules\Tenancy\Models\Company;
use App\Modules\Tenancy\TenantContext;
use App\Support\Http\ProblemException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Removes the logo (US-TEN-04): the reference goes away (`has_logo` is false) and the object is deleted from the bucket.
 * Without a logo there is nothing to remove (404, like the read).
 */
final class RemoveCompanyLogo
{
    public function __construct(
        private readonly LogoUploads $logos,
        private readonly TenantContext $tenant,
        private readonly RecordAuditEvent $audit,
    ) {}

    public function handle(): void
    {
        $key = DB::transaction(function (): string {
            $company = Company::query()->lockForUpdate()->findOrFail($this->tenant->id());
            $key = $company->logo_storage_key ?? throw new ProblemException('not_found');

            $company->forceFill(['logo_storage_key' => null, 'logo_content_type' => null, 'logo_etag' => null])->save();
            $this->audit->handle('company.settings_updated', (string) $company->getKey(), ['logo' => ['old' => true, 'new' => false]]);

            return $key;
        });

        try {
            $this->logos->discard($key);
        } catch (Throwable $e) {
            Log::warning('files.logo.discard_failed', ['company_id' => $this->tenant->id(), 'exception' => $e::class]);
        }
    }
}
