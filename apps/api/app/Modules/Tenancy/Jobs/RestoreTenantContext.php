<?php

namespace App\Modules\Tenancy\Jobs;

use App\Modules\Tenancy\Models\Company;
use App\Modules\Tenancy\TenantContext;
use Closure;
use RuntimeException;

/**
 * Job middleware: sets the tenant of the job, runs it and always clears the context (multi-tenancy.md 5.1).
 */
final class RestoreTenantContext
{
    public function __construct(private readonly TenantContext $tenant) {}

    public function handle(TenantAwareJob $job, Closure $next): mixed
    {
        $this->tenant->set($job->companyId);

        try {
            if (! Company::query()->whereKey($job->companyId)->exists()) {
                throw new RuntimeException('Company of the job does not exist.');
            }

            return $next($job);
        } finally {
            $this->tenant->clear();
        }
    }
}
