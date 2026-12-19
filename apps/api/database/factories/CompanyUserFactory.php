<?php

namespace Database\Factories;

use App\Modules\Identity\Models\CompanyUser;
use App\Modules\Identity\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * Needs a tenant context and an existing role (the FK is (company_id, role_key)).
 *
 * @extends Factory<CompanyUser>
 */
class CompanyUserFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return ['user_id' => User::factory(), 'role_key' => 'technician', 'status' => 'active'];
    }

    public function role(string $key): static
    {
        return $this->state(['role_key' => $key]);
    }
}
