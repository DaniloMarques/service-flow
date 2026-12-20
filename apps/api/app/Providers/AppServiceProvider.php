<?php

namespace App\Providers;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // A lazy load is a hidden N+1 query: it throws everywhere but in production (ADR-0007 item 6, NFR-PERF-05)
        Model::preventLazyLoading(! $this->app->isProduction());
    }
}
