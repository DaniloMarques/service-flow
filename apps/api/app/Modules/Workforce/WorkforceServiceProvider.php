<?php

namespace App\Modules\Workforce;

use App\Modules\Identity\Contracts\TechnicianLifecycle;
use App\Modules\Workforce\Contracts\TechnicianOrderGuard;
use App\Modules\Workforce\Models\Technician;
use App\Modules\Workforce\Policies\TechnicianPolicy;
use App\Modules\Workforce\Support\NoTechnicianOrders;
use App\Modules\Workforce\Support\TechnicianProfiles;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class WorkforceServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // The work orders module rebinds this to the implementation that reads the orders.
        $this->app->bind(TechnicianOrderGuard::class, NoTechnicianOrders::class);
        // Registered after Identity (bootstrap/providers.php), so this replaces its "no profiles" answer
        $this->app->bind(TechnicianLifecycle::class, TechnicianProfiles::class);
    }

    public function boot(): void
    {
        Gate::policy(Technician::class, TechnicianPolicy::class);
    }
}
