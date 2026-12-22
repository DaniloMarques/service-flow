<?php

namespace App\Modules\Identity\Models;

use App\Modules\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * @property Carbon $expires_at
 * @property Carbon|null $accepted_at
 * @property Carbon|null $last_sent_at
 *
 * An invitation to join the company with a role (data-model.md 7.8, BR-USR-02). It holds the SHA-256 of the token, never the
 * token. The state is derived, not stored: pending, accepted or expired. A re-invitation or a resend rotates `token_hash` and
 * `expires_at` of the same row, which is what makes the previous link stop working.
 */
class Invitation extends Model
{
    use BelongsToTenant, HasUuids;

    public const PENDING = 'pending';

    public const ACCEPTED = 'accepted';

    public const EXPIRED = 'expired';

    protected $fillable = ['email', 'role_key', 'token_hash', 'expires_at', 'last_sent_at', 'created_by', 'accepted_at', 'accepted_user_id'];

    protected $hidden = ['token_hash'];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'last_sent_at' => 'datetime', 'accepted_at' => 'datetime'];
    }

    public function derivedStatus(): string
    {
        return match (true) {
            $this->accepted_at !== null => self::ACCEPTED,
            $this->expires_at->isPast() => self::EXPIRED,
            default => self::PENDING,
        };
    }
}
