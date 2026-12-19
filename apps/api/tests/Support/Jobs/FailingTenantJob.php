<?php

namespace Tests\Support\Jobs;

use RuntimeException;

class FailingTenantJob extends ObserveTenantJob
{
    protected function afterObserving(): void
    {
        throw new RuntimeException('job failed on purpose');
    }
}
