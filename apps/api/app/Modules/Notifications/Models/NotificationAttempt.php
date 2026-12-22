<?php

namespace App\Modules\Notifications\Models;

use App\Modules\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/** One try to send a notification: when, the result and a sanitized error (BR-NOT-05). Append only. */
class NotificationAttempt extends Model
{
    use BelongsToTenant, HasUuids;

    public $timestamps = false;

    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $fillable = ['notification_id', 'attempted_at', 'outcome', 'error'];

    protected function casts(): array
    {
        return ['attempted_at' => 'datetime'];
    }
}
