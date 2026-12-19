<?php

namespace Database\Factories;

use App\Modules\Tenancy\Models\Company;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * The id is generated up front: the tenant context must hold it before the INSERT (RLS on companies).
 *
 * @extends Factory<Company>
 */
class CompanyFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'id' => (string) Str::uuid7(),
            'name' => fake()->company(),
            'locale' => 'pt-BR',
            'currency_code' => 'BRL',
            'timezone' => 'America/Sao_Paulo',
        ];
    }

    public function demo(): static
    {
        return $this->state(['is_demo' => true]);
    }
}
