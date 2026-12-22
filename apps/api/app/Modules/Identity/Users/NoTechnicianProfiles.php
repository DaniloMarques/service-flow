<?php

namespace App\Modules\Identity\Users;

use App\Modules\Identity\Contracts\TechnicianLifecycle;
use Illuminate\Database\Eloquent\Builder;

/** The answer when the technician profiles are not loaded (Workforce replaces the binding): no profile, nothing to block or to touch. */
final class NoTechnicianProfiles implements TechnicianLifecycle
{
    public function profileIds(array $userIds): array
    {
        return [];
    }

    public function activeOrders(string $userId): array
    {
        return ['orders' => [], 'total' => 0];
    }

    public function lockProfile(string $userId): void {}

    public function deactivateProfile(string $userId): void {}

    public function reactivateProfile(string $userId): void {}

    public function restrictToProfiles(Builder $members, bool $withProfile): void
    {
        if ($withProfile) {
            $members->whereRaw('false');
        }
    }
}
