<?php

namespace App\Modules\Audit\Models;

use App\Modules\Tenancy\Concerns\BelongsToTenant;
use Database\Factories\AuditLogFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * Append-only audit event (data-model.md 7.20). No updates: the database refuses them.
 */
#[UseFactory(AuditLogFactory::class)]
class AuditLog extends Model
{
    /** @use HasFactory<AuditLogFactory> */
    use BelongsToTenant, HasFactory, HasUuids;

    public $timestamps = false;

    // occurred_at is timestamptz(6): keep the microseconds (the default format cuts them).
    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $fillable = [
        'entity_type', 'entity_id', 'event_type', 'actor_user_id', 'actor_type',
        'occurred_at', 'changes', 'restricted_changes', 'reason', 'request_id',
    ];

    protected function casts(): array
    {
        return ['occurred_at' => 'datetime', 'changes' => 'array', 'restricted_changes' => 'array'];
    }
}
