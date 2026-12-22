<?php

namespace App\Modules\Catalog\Policies;

use App\Modules\Catalog\Models\Service;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Facades\Gate;

/** The second line behind the route permission (BR-PER-09, BR-SVC-07): the price is a separate ability, `finance.view`. */
final class ServicePolicy
{
    public function view(Authenticatable $user, Service $service): bool
    {
        return Gate::forUser($user)->allows('services.view');
    }

    public function manage(Authenticatable $user, Service $service): bool
    {
        return Gate::forUser($user)->allows('services.manage');
    }

    public function viewPrice(Authenticatable $user, Service $service): bool
    {
        return Gate::forUser($user)->allows('finance.view');
    }
}
