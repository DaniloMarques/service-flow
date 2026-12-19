<?php

namespace App\Modules\Tenancy;

use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;

/**
 * Worker lifecycle: reset before a job starts and after it ends (success, exception or failure),
 * so a long-lived worker never carries a tenant from one job to the next (ISO-43).
 */
final class ResetTenantContextOnQueueEvents
{
    public function __construct(private readonly TenantContext $tenant) {}

    public function handle(JobProcessing|JobProcessed|JobFailed|JobExceptionOccurred $event): void
    {
        $this->tenant->clear(force: true);
    }
}
