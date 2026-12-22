<?php

namespace App\Modules\Workforce;

use App\Modules\Identity\Contracts\TechnicianLifecycle;
use App\Modules\Workforce\Models\Technician;
use App\Modules\Workforce\Policies\TechnicianPolicy;
use App\Modules\Workforce\Support\TechnicianProfiles;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class WorkforceServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Registered after Identity (bootstrap/providers.php), so this replaces its "no profiles" answer
        $this->app->bind(TechnicianLifecycle::class, TechnicianProfiles::class);
    }

    public function boot(): void
    {
        Gate::policy(Technician::class, TechnicianPolicy::class);
    }
}
