<?php

namespace App\Modules\Identity\Actions;

use App\Modules\Files\Attachments\AttachmentRecord;
use App\Modules\Files\Delivery\AttachmentDelivery;
use App\Modules\Tenancy\Models\Company;
use App\Modules\Tenancy\TenantContext;
use App\Support\Http\ProblemException;
use Illuminate\Http\Response;

/**
 * The authorized read of the logo: any signed in member of the company may see it, so the route needs no permission,
 * and the file is handed to the proxy by the delivery of the Files module (X-Accel-Redirect, nosniff, no store). A company
 * without a logo answers 404.
 */
final class DeliverCompanyLogo
{
    public function __construct(private readonly TenantContext $tenant, private readonly AttachmentDelivery $delivery) {}

    public function handle(): Response
    {
        $company = Company::query()->findOrFail($this->tenant->id());

        if ($company->logo_storage_key === null || $company->logo_content_type === null) {
            throw new ProblemException('not_found');
        }

        return $this->delivery->response(new AttachmentRecord(
            id: (string) $company->getKey(),
            companyId: (string) $company->getKey(),
            storageKey: $company->logo_storage_key,
            contentType: $company->logo_content_type,
            declaredSizeBytes: 0,
            status: AttachmentRecord::AVAILABLE,
        ));
    }
}
