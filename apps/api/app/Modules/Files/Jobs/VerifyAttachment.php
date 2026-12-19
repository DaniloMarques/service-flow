<?php

namespace App\Modules\Files\Jobs;

use App\Modules\Files\Attachments\AttachmentVerifier;
use App\Modules\Tenancy\Jobs\TenantAwareJob;
use App\Support\Queue\UsesQueueProfile;
use Illuminate\Support\Facades\Log;

/**
 * Queue `files`: verifies one uploaded attachment (real size, content type, magic bytes) and marks it available
 * or rejected, deleting the object when rejected. Payload: ids only. Idempotent by state: the verifier reads the row
 * and the update is conditional on `pending`, so a second run changes nothing.
 */
class VerifyAttachment extends TenantAwareJob
{
    use UsesQueueProfile;

    public function __construct(string $companyId, public readonly string $attachmentId, public readonly ?string $requestId = null)
    {
        parent::__construct($companyId);
        $this->applyQueueProfile();
        $this->afterCommit();
    }

    public function handle(AttachmentVerifier $verifier): void
    {
        $outcome = $verifier->verify($this->attachmentId);

        // Ids only: never the storage key, which carries the company and the order
        Log::info('files.attachment.verified', [
            'attachment_id' => $this->attachmentId,
            'company_id' => $this->companyId,
            'outcome' => $outcome->value,
            'request_id' => $this->requestId,
        ]);
    }

    protected function profileQueue(): string
    {
        return 'files';
    }
}
