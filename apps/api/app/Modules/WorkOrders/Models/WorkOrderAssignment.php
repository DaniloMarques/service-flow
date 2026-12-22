<?php

namespace App\Modules\WorkOrders\Models;

use App\Modules\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * An interval in which a technician was the one responsible for an order (data-model.md 7.18, BR-WO-21): written once and only closed
 * afterwards (a trigger refuses any other change). The current one has no `unassigned_at`; the order mirrors it in `technician_id` (5.6).
 * Written by `TransitionWorkOrder` (assign, unassign) and `ReassignWorkOrder`, in the same transaction that changes `technician_id`.
 *
 * @property string $work_order_id
 * @property string $technician_id
 * @property Carbon $assigned_at
 * @property Carbon|null $unassigned_at
 */
class WorkOrderAssignment extends Model
{
    use BelongsToTenant, HasUuids;

    public $timestamps = false;

    // timestamptz(6): keep the microseconds (the default format cuts them), so the instant of a change is the same in the order and in its history
    protected $dateFormat = 'Y-m-d H:i:s.u';

    protected $fillable = ['work_order_id', 'technician_id', 'assigned_at', 'assigned_by', 'unassigned_at', 'unassigned_by', 'end_reason'];

    protected function casts(): array
    {
        return ['assigned_at' => 'datetime', 'unassigned_at' => 'datetime'];
    }
}
