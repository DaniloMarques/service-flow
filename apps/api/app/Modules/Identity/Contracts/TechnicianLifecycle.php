<?php

namespace App\Modules\Identity\Contracts;

use Illuminate\Database\Eloquent\Builder;

/**
 * What the user administration needs from the technician profile and from the orders, without knowing either (the
 * Workforce and WorkOrders modules depend on Identity, not the other way round). The Workforce module binds the real
 * implementation (technician profiles); the orders it asks about are still a port of its own that the orders package
 * binds, so until then there are no orders to block on. NoTechnicianProfiles is the answer when Workforce is not loaded.
 */
interface TechnicianLifecycle
{
    /**
     * The technician profile ids of the users in the active company (user id => profile id); a user without a profile is absent.
     *
     * @param  list<string>  $userIds
     * @return array<string, string>
     */
    public function profileIds(array $userIds): array;

    /**
     * Orders in `assigned`, `scheduled`, `in_progress` or `waiting` assigned to the user (BR-TEC-03), up to 50, and the total.
     *
     * @return array{orders: list<array{id: string, number: string, status: string}>, total: int}
     */
    public function activeOrders(string $userId): array;

    /** Deactivates the profile together with the link or the role (same action as `POST /technicians/{id}/deactivate`). */
    public function deactivateProfile(string $userId): void;

    public function reactivateProfile(string $userId): void;

    /**
     * Restricts a query of the members (rows of `company_user`) to the users that have a technician profile, archived ones included
     * (one profile per user, so an archived profile still counts), or to those that have none: the filter `has_technician_profile`
     * of `GET /users` and the selector of SCR-18.
     *
     * @param  Builder<*>  $members
     */
    public function restrictToProfiles(Builder $members, bool $withProfile): void;
}
