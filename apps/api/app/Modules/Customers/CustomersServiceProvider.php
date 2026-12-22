<?php

namespace App\Modules\Customers;

use App\Modules\Customers\Contracts\CustomerOrderGuard;
use App\Modules\Customers\Models\Customer;
use App\Modules\Customers\Policies\CustomerPolicy;
use App\Modules\Customers\Support\NoCustomerOrders;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\ServiceProvider;

class CustomersServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // The work orders module rebinds this to the implementation that reads the orders.
        $this->app->bind(CustomerOrderGuard::class, NoCustomerOrders::class);
    }

    public function boot(): void
    {
        Gate::policy(Customer::class, CustomerPolicy::class);
    }
}
