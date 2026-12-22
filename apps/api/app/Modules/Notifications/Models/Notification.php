<?php

namespace App\Modules\Notifications\Models;

use App\Modules\Notifications\NotificationStatus;
use App\Modules\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * @property NotificationStatus $status
 * @property int $attempts
 *
 * One message of the outbox (data-model.md 7.24). `recipient_email` is personal data (180 days, BR-NOT-10) and the row never
 * holds the secret of the message: the invitation token travels only in the encrypted payload of the job.
 */
class Notification extends Model
{
    use BelongsToTenant, HasUuids;

    protected $fillable = [
        'type', 'channel', 'recipient_email', 'recipient_user_id', 'subject_type', 'subject_id', 'locale', 'dedup_key',
        'status', 'provider', 'attempts', 'next_attempt_at', 'sent_at', 'last_error',
    ];

    protected function casts(): array
    {
        return [
            'status' => NotificationStatus::class,
            'attempts' => 'integer',
            'next_attempt_at' => 'datetime',
            'sent_at' => 'datetime',
        ];
    }
}
