<?php

namespace Database\Seeders;

use App\Modules\Identity\Actions\RegisterCompany;
use App\Modules\Identity\Models\CompanyUser;
use App\Modules\Identity\Models\User;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Two fictitious companies (A and B) with one user per internal role, to exercise isolation by hand.
 * Local only, flagged is_demo. All data is invented; the password comes from SEED_USER_PASSWORD.
 */
class DevelopmentSeeder extends Seeder
{
    private const COMPANIES = ['a' => 'Empresa Demo A', 'b' => 'Empresa Demo B'];

    private const EXTRA_ROLES = ['administrator', 'dispatcher', 'technician'];

    public function run(RegisterCompany $register, TenantContext $tenant): void
    {
        if (! app()->environment('local')) {
            throw new RuntimeException('The development seeder runs only in the local environment.');
        }

        $password = (string) config('serviceflow.seed_password');

        foreach (self::COMPANIES as $slug => $name) {
            $ownerEmail = "owner.$slug@example.test";
            if (User::query()->where('email', $ownerEmail)->exists()) {
                continue;
            }

            DB::transaction(function () use ($register, $tenant, $slug, $name, $ownerEmail, $password): void {
                $company = $register->handle(
                    ['name' => $name, 'is_demo' => true],
                    ['name' => "Owner $slug", 'email' => $ownerEmail, 'password' => $password],
                );

                foreach (self::EXTRA_ROLES as $role) {
                    $user = User::query()->create([
                        'name' => ucfirst($role)." $slug",
                        'email' => "$role.$slug@example.test",
                        'password' => $password,
                    ]);
                    CompanyUser::query()->create(['user_id' => $user->getKey(), 'role_key' => $role]);
                }

                $tenant->clear();
                $this->command?->info("Created $company->name");
            });
        }
    }
}
