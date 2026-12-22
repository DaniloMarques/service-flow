<?php

namespace App\Modules\WorkOrders\Models;

use App\Modules\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One row per transition of status (data-model.md 7.19, BR-AUD-01), append-only in the database, written by `TransitionWorkOrder` in the
 * same transaction as the change (the database refuses a status that moves without its row). The CHECK of the 18 transitions is the one of
 * `Workflow::TRANSITIONS`. The creation of an order is not a transition: its event is `work_order.created` of the audit log (6.2).
 *
 * @property string $work_order_id
 * @property string $transition_code
 * @property string $from_status
 * @property string $to_status
 * @property string|null $reason
 * @property Carbon $occurred_at
 */
class WorkOrderStatusHistory extends Model
{
    use BelongsToTenant, HasUuids;

    protected $table = 'work_order_status_history';

    // timestamptz(6): keep the microseconds (the default format cuts them), so the instant of a change is the same in the order and in its history
    protected $dateFormat = 'Y-m-d H:i:s.u';

    public $timestamps = false;

    protected $fillable = ['work_order_id', 'transition_code', 'from_status', 'to_status', 'actor_user_id', 'actor_type', 'occurred_at', 'reason', 'waiting_reason', 'note', 'outcome', 'request_id'];

    protected function casts(): array
    {
        return ['occurred_at' => 'datetime'];
    }
}
