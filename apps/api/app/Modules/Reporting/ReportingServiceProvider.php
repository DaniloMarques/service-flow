<?php

namespace App\Modules\Reporting;

use App\Modules\Tenancy\TenantCache;
use App\Modules\WorkOrders\Models\WorkOrder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ServiceProvider;

/**
 * The dashboard is the first reader of the orders that keeps what it read, so it is the one that listens to them: every save of an order (creation,
 * edition, transition, assignment, rescheduling, result) retires the cached answers of the company once the transaction COMMITS (never before: an answer
 * read before the commit would otherwise be stored under the new generation). WorkOrders does not know about this module (ADR-0014, ARQ-11).
 */
class ReportingServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        WorkOrder::saved(fn () => DB::afterCommit(fn () => $this->app->make(TenantCache::class)->invalidate()));
    }
}
