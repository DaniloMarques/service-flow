<?php

namespace App\Modules\Identity\Actions;

use App\Modules\Identity\Models\CompanyUser;
use App\Modules\Identity\Models\User;
use App\Modules\Tenancy\Models\Company;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Atomic company signup (BR-TEN-11, multi-tenancy.md 10): company, roles, grants, counter, owner
 * account and link in one transaction. The company id is generated first so the tenant context
 * (and the RLS policy of companies) accepts the INSERT. Any failure rolls everything back.
 * The HTTP endpoint, session and audit event belong to the authentication layer.
 */
final class RegisterCompany
{
    public function __construct(
        private readonly TenantContext $tenant,
        private readonly TenantProvisioner $provisioner,
    ) {}

    /**
     * @param  array{name: string, ...}  $company
     * @param  array{name: string, email: string, password: string}  $owner
     */
    public function handle(array $company, array $owner): Company
    {
        try {
            return DB::transaction(fn (): Company => $this->register($company, $owner));
        } catch (Throwable $e) {
            // The session setting is rolled back with the transaction: bring the memory state in line.
            $this->tenant->clear();

            throw $e;
        }
    }

    /**
     * @param  array{name: string, ...}  $company
     * @param  array{name: string, email: string, password: string}  $owner
     */
    private function register(array $company, array $owner): Company
    {
        $id = (string) Str::uuid7();

        $model = new Company;
        $model->id = $id;
        $this->tenant->set($id);
        $model->fill($company)->save();

        $this->provisioner->provision($model);

        $user = User::query()->create([...$owner, 'email' => mb_strtolower(trim($owner['email']))]);
        CompanyUser::query()->create(['user_id' => $user->getKey(), 'role_key' => 'owner']);

        $this->tenant->set($id, $user->getKey(), 'owner');

        return $model;
    }
}
