<?php

namespace App\Providers;

use App\Support\Docs\ApiDocsController;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Route;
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

        // Local API documentation: a page of the contract for the developer, never present anywhere else
        if (self::devDocsAllowed($this->app->environment())) {
            Route::get('api/dev/docs', [ApiDocsController::class, 'page']);
            Route::get('api/dev/docs/openapi.yaml', [ApiDocsController::class, 'spec']);
            Route::get('api/dev/docs/redoc.js', [ApiDocsController::class, 'script']);
        }
    }

    /** The documentation routes exist only in the `local` environment: not in testing, staging or production. */
    public static function devDocsAllowed(string $environment): bool
    {
        return $environment === 'local';
    }
}
