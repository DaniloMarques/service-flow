<?php

namespace App\Modules\Tenancy;

use App\Modules\Tenancy\Console\PruneIdempotencyKeys;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\ServiceProvider;

class TenancyServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Scoped: one context per request, and per job in a long-lived worker.
        $this->app->scoped(TenantContext::class);
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([PruneIdempotencyKeys::class]);
        }

        Event::listen(
            [JobProcessing::class, JobProcessed::class, JobFailed::class, JobExceptionOccurred::class],
            ResetTenantContextOnQueueEvents::class,
        );

        // Commands start without a tenant; the maintenance and seed commands set their own.
        Event::listen(CommandStarting::class, fn () => $this->app->make(TenantContext::class)->clear(force: true));

        Queue::looping(fn () => $this->app->make(TenantContext::class)->clear());
    }
}
