<?php

namespace App\Modules\Identity\Actions;

use App\Modules\Identity\Models\Role;
use App\Modules\Identity\Models\RolePermission;
use App\Modules\Identity\Rbac\PermissionMatrix;
use App\Modules\Tenancy\Models\Company;
use App\Modules\Tenancy\Models\CompanyCounter;
use Illuminate\Support\Str;

/**
 * Per-company seed (multi-tenancy.md 9.3): the five system roles, their grants for the
 * current phase and the counter row. One class for signup, demo data and tests, so the matrix
 * and the database cannot drift. The tenant context must already be set to the company.
 */
class TenantProvisioner
{
    public function provision(Company $company): void
    {
        foreach (PermissionMatrix::roles() as $key) {
            $role = Role::query()->create([
                'key' => $key,
                'name' => Str::headline($key),
                'is_system' => true,
            ]);

            $rows = [];
            foreach (PermissionMatrix::grantsFor($key) as $code => $scope) {
                $rows[] = [
                    'company_id' => $company->getKey(),
                    'role_id' => $role->getKey(),
                    'permission_code' => $code,
                    'scope' => $scope,
                ];
            }

            RolePermission::query()->insert($rows);
        }

        CompanyCounter::query()->create(['name' => 'work_order', 'last_value' => 0]);
    }
}
