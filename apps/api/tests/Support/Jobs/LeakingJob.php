<?php

namespace Tests\Support\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Tests\Support\Sql;

/** Simulates a buggy job that leaves a tenant in the database session without using the TenantContext. */
class LeakingJob implements ShouldQueue
{
    use Dispatchable, Queueable;

    public function __construct(public readonly string $leakedCompanyId) {}

    public function handle(): void
    {
        Sql::tenant('pgsql', $this->leakedCompanyId);
    }
}
