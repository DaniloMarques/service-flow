<?php

namespace App\Modules\Catalog\Policies;

use App\Modules\Catalog\Models\ServiceCategory;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Gate;

/** The second line behind the route permission (BR-PER-09): reading is `services.view` (every role of the company), changing is `services.manage`. */
final class ServiceCategoryPolicy
{
    public function view(Authenticatable $user, ServiceCategory $category): bool
    {
        return Gate::forUser($user)->allows('services.view');
    }

    public function manage(Authenticatable $user, ServiceCategory $category): bool
    {
        return Gate::forUser($user)->allows('services.manage');
    }
}
