<?php

namespace App\Modules\Reporting\Actions;

use App\Modules\Identity\Models\User;
use App\Modules\Identity\Rbac\PermissionChecker;
use App\Modules\Reporting\Queries\DashboardIndicators;
use App\Modules\Reporting\Support\DashboardFilters;
use App\Modules\Tenancy\TenantCache;
use App\Modules\Tenancy\TenantContext;
use App\Modules\WorkOrders\Queries\WorkOrderQuery;
use App\Support\Http\ProblemException;
use LogicException;

/**
 * `GET /dashboard` (US-DSH-01 to 05): the scope of the role, the filter the role may not use, and the answer, kept for at most 60 seconds (BR-DASH-00 g).
 *
 * The cache key has the company (`TenantCache`), the role, the scope, the user when the scope is `own` (two technicians never share an answer),
 * and the resolved filters. The key is built BEFORE the numbers are read, so an answer computed while an order changes lands under the generation
 * that the change has already retired. Every change of an order retires the generation of the company (`ReportingServiceProvider`).
 */
final class GetDashboard
{
    public const TTL_SECONDS = 60;

    public function __construct(
        private readonly PermissionChecker $permissions,
        private readonly WorkOrderQuery $orders,
        private readonly DashboardIndicators $indicators,
        private readonly TenantCache $cache,
        private readonly TenantContext $tenant,
    ) {}

    /**
     * @return array<string, mixed>
     *
     * @throws ProblemException 403 `field_forbidden` (the Technician asks for a technician)
     */
    public function handle(User $actor, DashboardFilters $filters): array
    {
        $own = $this->permissions->scope($actor, 'dashboard.view') === 'own';

        if ($own && $filters->technicianId !== null) {
            throw new ProblemException('field_forbidden', ['field' => 'technician_id']);
        }
        // The panel of a role that sees its own orders must be built from the orders that role sees: the two scopes are one in the matrix, and this keeps them so
        if ($own && $this->orders->seesAll($actor)) {
            throw new LogicException('A dashboard scope of "own" over a visibility of "all" would show the company to one person.');
        }

        $scope = $own ? 'own' : 'company';

        return $this->cache->remember(
            $this->key($scope, $actor, $filters),
            self::TTL_SECONDS,
            fn (): array => $this->indicators->compute($actor, $filters, $scope),
        );
    }

    /** The key (without the company and the generation, which `TenantCache` adds). */
    public function key(string $scope, User $actor, DashboardFilters $filters): string
    {
        return implode(':', [
            'dashboard',
            $this->tenant->roleKey() ?? 'none',
            $scope,
            $scope === 'own' ? (string) $actor->getKey() : 'all',
            $filters->fingerprint(),
        ]);
    }
}
