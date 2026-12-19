<?php

namespace Tests\Support\Jobs;

use App\Modules\Identity\Models\Role;
use App\Modules\Tenancy\Jobs\TenantAwareJob;
use App\Modules\Tenancy\TenantContext;
use Tests\Support\Sql;

/** Records the tenant it runs under, as seen by the application and by the database session. */
class ObserveTenantJob extends TenantAwareJob
{
    /** @var list<array<string, mixed>> */
    public static array $log = [];

    public function handle(): void
    {
        static::$log[] = [
            'job' => static::class,
            'declared' => $this->companyId,
            'context' => app(TenantContext::class)->idOrNull(),
            'session' => Sql::session()['company'],
            'roles_visible' => Role::query()->count(),
        ];

        $this->afterObserving();
    }

    protected function afterObserving(): void {}
}
