<?php

namespace Database\Factories;

use App\Modules\Audit\Models\AuditLog;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<AuditLog>
 */
class AuditLogFactory extends Factory
{
    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'entity_type' => 'company',
            'entity_id' => (string) Str::uuid7(),
            'event_type' => 'company.settings_updated',
            'actor_type' => 'system',
            'occurred_at' => now(),
            'changes' => ['timezone' => ['old' => 'UTC', 'new' => 'America/Sao_Paulo']],
        ];
    }
}
