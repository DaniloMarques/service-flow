<?php

namespace App\Modules\Identity\Actions;

use App\Modules\Audit\Actions\RecordAuditEvent;
use App\Modules\Files\Branding\LogoUploads;
use App\Modules\Tenancy\Models\Company;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Confirms the logo the browser just sent (US-TEN-04, BR-SEC-03): the object is verified synchronously (real size, type, magic
 * bytes; a bad one is deleted and answers 422 on `upload_id`), then it becomes the logo of the company and the previous
 * object is deleted (the retention routine of the contract does not exist yet, and an unreferenced private file is not worth
 * keeping). The change is audited as a settings update.
 */
final class ConfirmCompanyLogo
{
    public function __construct(
        private readonly LogoUploads $logos,
        private readonly TenantContext $tenant,
        private readonly RecordAuditEvent $audit,
    ) {}

    public function handle(string $uploadId): Company
    {
        $logo = $this->logos->verify($uploadId);

        $previousKey = null;

        $company = DB::transaction(function () use ($logo, &$previousKey): Company {
            $company = Company::query()->lockForUpdate()->findOrFail($this->tenant->id());
            $previousKey = $company->logo_storage_key;

            $company->forceFill(['logo_storage_key' => $logo->key, 'logo_content_type' => $logo->contentType, 'logo_etag' => $logo->etag])->save();
            $this->audit->handle('company.settings_updated', (string) $company->getKey(), ['logo' => ['old' => $previousKey !== null, 'new' => true]]);

            return $company;
        });

        if ($previousKey !== null && $previousKey !== $logo->key) {
            $this->discard($previousKey);
        }

        return $company;
    }

    private function discard(string $key): void
    {
        try {
            $this->logos->discard($key);
        } catch (Throwable $e) {
            // The logo is already replaced: an object that could not be deleted is not worth failing the request for.
            Log::warning('files.logo.discard_failed', ['company_id' => $this->tenant->id(), 'exception' => $e::class]);
        }
    }
}
