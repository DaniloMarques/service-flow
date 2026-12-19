<?php

namespace Database\Factories;

use App\Modules\Identity\Models\Role;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Role>
 */
class RoleFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return ['key' => 'role_'.fake()->unique()->lexify('????'), 'name' => fake()->word(), 'is_system' => false];
    }
}
