<?php

namespace App\Modules\Customers\Policies;

use App\Modules\Customers\Models\Customer;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Gate;

/**
 * What a user may do with a customer of the active company (BR-PER-06, BR-PER-09, BR-PER-12). The route permission is the first
 * check (403 before the id is looked up); this is the second one, on the customer that was found, so an Action called from any
 * other entry point cannot skip it. Every ability is the permission of the matrix: the Technician and the Customer hold none of
 * them in the MVP, so neither lists, reads, nor reveals a customer (the data of the customer reaches the Technician only inside
 * the orders he sees).
 */
final class CustomerPolicy
{
    public function view(Authenticatable $user, Customer $customer): bool
    {
        return Gate::forUser($user)->allows('customers.view');
    }

    public function update(Authenticatable $user, Customer $customer): bool
    {
        return Gate::forUser($user)->allows('customers.update');
    }

    /** Equipment has its own permission (`customers.assets`). */
    public function manageAssets(Authenticatable $user, Customer $customer): bool
    {
        return Gate::forUser($user)->allows('customers.assets');
    }

    /** Archiving needs `customers.delete` (Owner and Administrator; the Dispatcher does not archive, BR-PER-09). */
    public function archive(Authenticatable $user, Customer $customer): bool
    {
        return Gate::forUser($user)->allows('customers.delete');
    }

    public function revealDocument(Authenticatable $user, Customer $customer): bool
    {
        return Gate::forUser($user)->allows('customers.view_sensitive');
    }
}
