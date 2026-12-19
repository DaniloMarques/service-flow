<?php

namespace App\Modules\Identity;

use App\Modules\Identity\Console\PruneRememberTokens;
use App\Modules\Identity\Contracts\ActiveCompanyResolver;
use App\Modules\Identity\Http\SessionActiveCompanyResolver;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Rbac\PermissionChecker;
use App\Modules\Identity\Rbac\PermissionMatrix;
use App\Modules\Identity\Support\RateLimits;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class IdentityServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->scoped(PermissionChecker::class);
        $this->app->bind(ActiveCompanyResolver::class, SessionActiveCompanyResolver::class);
    }

    public function boot(): void
    {
        RateLimits::register();

        if ($this->app->runningInConsole()) {
            $this->commands([PruneRememberTokens::class]);
        }

        // One Gate ability per catalog permission; any other ability is denied by default.
        foreach (PermissionMatrix::codes() as $code) {
            Gate::define($code, fn (User $user): bool => $this->app->make(PermissionChecker::class)->allows($user, $code));
        }
    }
}
