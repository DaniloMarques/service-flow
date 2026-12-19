<?php

namespace App\Modules\Identity\Auth;

use App\Modules\Identity\Models\CompanyUser;
use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Rbac\PermissionChecker;
use App\Modules\Tenancy\Models\Company;
use App\Modules\Tenancy\TenantContext;
use App\Support\Http\ProblemException;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;

/**
 * Builds the `Me` schema of the contract: user, active company, link, permissions and session limits.
 * Values are read from the database inside the tenant of the active company, never from the client (BR-TEN-10).
 */
final class MePresenter
{
    public function __construct(
        private readonly TenantContext $tenant,
        private readonly PermissionChecker $permissions,
        private readonly AccountDirectory $accounts,
        private readonly SessionManager $sessions,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function present(Request $request, User $user, string $companyId): array
    {
        $links = $this->accounts->activeLinks($user);
        $active = $links->first(fn (CompanyUser $link): bool => (string) $link->company_id === $companyId)
            // The link vanished between the check and the answer (BR-USR-06): the session is over.
            ?? throw new ProblemException('session_revoked');

        $context = $this->tenant->run($companyId, function () use ($user, $active, $links, $companyId): array {
            $company = Company::query()->findOrFail($companyId);
            $role = Role::query()->where('key', $active->role_key)->first();

            return [
                'user' => ['id' => $user->getKey(), 'name' => $user->name, 'email' => $user->email],
                'company' => [
                    'id' => $company->getKey(),
                    'name' => $company->name,
                    'locale' => $company->locale,
                    'currency_code' => $company->currency_code,
                    'timezone' => $company->timezone,
                    'has_logo' => $company->logo_storage_key !== null,
                ],
                'membership' => [
                    'role_key' => $active->role_key,
                    'role_name' => $role !== null ? $role->name : $active->role_key,
                    'status' => 'active',
                    'joined_at' => CarbonImmutable::parse($active->joined_at)->utc()->format('Y-m-d\TH:i:s\Z'),
                ],
                'memberships' => $links->map(fn (CompanyUser $link): array => [
                    'company_id' => (string) $link->company_id,
                    'company_name' => $this->companyName($user, $link),
                    'role_key' => $link->role_key,
                    'is_active_context' => (string) $link->company_id === $companyId,
                ])->values()->all(),
                'permissions' => (object) $this->permissions->grants($user),
            ];
        }, $user->getKey(), $active->role_key);

        return [
            ...$context,
            // Technician profiles arrive with the technicians table.
            'technician_id' => null,
            'session' => $this->sessions->info($request),
        ];
    }

    private function companyName(User $user, CompanyUser $link): string
    {
        // RLS shows one company at a time: read each name inside its own tenant.
        return $this->tenant->run((string) $link->company_id, fn (): string => (string) Company::query()->value('name'), $user->getKey(), $link->role_key);
    }
}
