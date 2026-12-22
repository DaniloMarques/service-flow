<?php

namespace App\Modules\WorkOrders;

use App\Modules\Customers\Contracts\CustomerOrderGuard;
use App\Modules\Files\Attachments\AttachmentRepository;
use App\Modules\Identity\Models\User;
use App\Modules\Workforce\Contracts\TechnicianOrderGuard;
use App\Modules\WorkOrders\Console\CleanupAttachments;
use App\Modules\WorkOrders\Models\WorkOrder;
use App\Modules\WorkOrders\Policies\WorkOrderPolicy;
use App\Modules\WorkOrders\Support\OrderAttachments;
use App\Modules\WorkOrders\Support\OrdersOfCustomers;
use App\Modules\WorkOrders\Support\OrdersOfTechnicians;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

/**
 * Binds the ports that Customers and Workforce declare to what knows the orders: the customers and the technicians ask whether orders
 * stop an archive or a deactivation, and only the module of the orders can answer (WorkOrders depends on them, never the other way, ADR-0014).
 * Registered after Customers and Workforce in `bootstrap/providers.php`, so the bindings below are the ones that stay.
 */
class WorkOrdersServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->bind(CustomerOrderGuard::class, OrdersOfCustomers::class);
        $this->app->bind(TechnicianOrderGuard::class, OrdersOfTechnicians::class);
        // The attachments table is this module's: the Files module verifies the objects through the port and finds this repository by name
        $this->app->bind(AttachmentRepository::PRODUCTION, OrderAttachments::class);
    }

    public function boot(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([CleanupAttachments::class]);
        }

        Gate::policy(WorkOrder::class, WorkOrderPolicy::class);
        // The board is the only ability that is not about one order, so it has a name of its own instead of a model
        Gate::define('view-work-order-board', fn (User $user): bool => $this->app->make(WorkOrderPolicy::class)->viewBoard($user));
    }
}
