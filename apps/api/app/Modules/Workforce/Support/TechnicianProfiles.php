<?php

namespace App\Modules\Workforce\Support;

use App\Modules\Audit\Actions\RecordAuditEvent;
use App\Modules\Identity\Contracts\TechnicianLifecycle;
use App\Modules\Identity\Models\CompanyUser;
use App\Modules\Workforce\Contracts\TechnicianOrderGuard;
use App\Modules\Workforce\Models\Technician;
use App\Support\Http\ProblemException;
use Illuminate\Database\Eloquent\Builder;

/**
 * What user administration (Identity) needs from the technician profiles: the real implementation of `TechnicianLifecycle` that
 * Workforce binds. Deactivating or reactivating a user, or changing the role of a technician, moves the profile in the same
 * transaction; the active orders come from the port `TechnicianOrderGuard` (bound by the work orders module). An archived profile is never
 * touched again (no restoration in the MVP, and an archived profile is never active).
 */
final class TechnicianProfiles implements TechnicianLifecycle
{
    public function __construct(private readonly TechnicianOrderGuard $orders, private readonly RecordAuditEvent $audit) {}

    public function profileIds(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        return Technician::withTrashed()->whereIn('user_id', $userIds)->pluck('id', 'user_id')->map(fn ($id): string => (string) $id)->all();
    }

    public function activeOrders(string $userId): array
    {
        $technician = Technician::withTrashed()->where('user_id', $userId)->first();

        return $technician === null ? ['orders' => [], 'total' => 0] : $this->orders->blocking((string) $technician->getKey());
    }

    /** @throws ProblemException 409 `technician_has_active_orders` with the list (BR-TEC-03); depends on the profile, never on the role */
    public function assertNoActiveOrders(string $userId): void
    {
        $blocking = $this->activeOrders($userId);
        if ($blocking['total'] > 0) {
            throw new ProblemException('technician_has_active_orders', ['blocking_orders' => $blocking['orders'], 'blocking_orders_total' => $blocking['total']]);
        }
    }

    public function lockProfile(string $userId): void
    {
        Technician::withTrashed()->where('user_id', $userId)->lockForUpdate()->first();
    }

    public function deactivateProfile(string $userId): void
    {
        $technician = Technician::query()->where('user_id', $userId)->where('is_active', true)->lockForUpdate()->first();
        if ($technician === null) {
            return;
        }

        $technician->forceFill(['is_active' => false])->save();
        $this->audit->handle('technician.deactivated', (string) $technician->getKey(), ['is_active' => ['old' => true, 'new' => false]]);
    }

    public function reactivateProfile(string $userId): void
    {
        // A profile is active only for an active link with the role `technician` (BR-TEC-01): a dispatcher who used to be one stays inactive
        $link = CompanyUser::query()->where('user_id', $userId)->first();
        if ($link === null || $link->status !== 'active' || $link->role_key !== 'technician') {
            return;
        }

        $technician = Technician::query()->where('user_id', $userId)->where('is_active', false)->lockForUpdate()->first();

        // The event of the user (`user.reactivated`) already says it; the catalog has no `technician.reactivated`
        $technician?->forceFill(['is_active' => true])->save();
    }

    public function restrictToProfiles(Builder $members, bool $withProfile): void
    {
        $exists = Technician::withTrashed()->toBase()->whereColumn('technicians.user_id', 'company_user.user_id')->select('technicians.id');

        $withProfile ? $members->whereExists($exists) : $members->whereNotExists($exists);
    }
}
