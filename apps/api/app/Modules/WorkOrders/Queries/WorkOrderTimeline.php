<?php

namespace App\Modules\WorkOrders\Queries;

use App\Modules\Identity\Models\User;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Workforce\Models\Technician;
use App\Support\Http\Listing\CursorQuery;
use App\Support\Http\Listing\CursorResponse;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The timeline of one order (US-WO-33, data-model.md 6.1): the union of `work_order_status_history` (one row per transition) and the events of
 * `audit_logs` of the order (creation, edition, assignment, appointment, result, and later the comments, attachments and materials), newest first,
 * by cursor. Events of the same transaction share the instant (the Actions capture it once), and the tie goes to the status row first and then to
 * the events by `id` (a UUID v7, so the order they were written in): `(occurred_at desc, rank asc, id desc)` is total, so a page never repeats or
 * skips a row, whatever is written while the user pages.
 *
 * The order must be one the user sees: `WorkOrderLookup::find` answers 404 for another company, another technician and an id that does not
 * exist, before this class reads anything. The cursor is bound to the company and to the order, so the cursor of another order is refused as a
 * forged one (422 on `cursor`).
 */
final class WorkOrderTimeline
{
    private const ORDER = [['e.occurred_at', 'desc'], ['e.rank', 'asc'], ['e.id', 'desc']];

    public function __construct(
        private readonly WorkOrderLookup $orders,
        private readonly TenantContext $tenant,
    ) {}

    /**
     * The names of the technician profiles that the events of a page point at (`assigned`, `unassigned`, `reassigned`), archived ones included:
     * the audit event keeps only the ids, and the line of the history says who.
     *
     * @param  Collection<int, \stdClass>  $rows
     * @return array<string, string> id of the profile => name
     */
    public function technicianNames(Collection $rows): array
    {
        $ids = $rows->flatMap(function (\stdClass $row): array {
            $change = is_string($row->changes) ? (json_decode($row->changes, true)['technician_id'] ?? null) : null;

            return is_array($change) ? array_values(array_filter([$change['old'] ?? null, $change['new'] ?? null], 'is_string')) : [];
        })->unique()->values();

        if ($ids->isEmpty()) {
            return [];
        }

        return Technician::withTrashed()->join('users', 'users.id', '=', 'technicians.user_id')
            ->whereIn('technicians.id', $ids)->pluck('users.name', 'technicians.id')->all();
    }

    /**
     * @return array{rows: Collection<int, \stdClass>, has_more: bool, next_cursor: string|null}
     */
    public function page(User $actor, string $workOrderId, CursorQuery $page): array
    {
        $order = $this->orders->find($workOrderId, $actor);
        $company = $this->tenant->id();
        $id = (string) $order->getKey();

        $statuses = DB::table('work_order_status_history as h')
            ->where('h.company_id', $company)->where('h.work_order_id', $id)
            ->selectRaw("h.id, 'status_change' as kind, 'status_changed' as event_type, h.occurred_at, h.actor_user_id, h.actor_type, h.transition_code, h.from_status, h.to_status, h.reason, h.note, h.waiting_reason, h.outcome, null::jsonb as changes, null::jsonb as restricted_changes, h.request_id, 0 as rank");

        $events = DB::table('audit_logs as a')
            ->where('a.company_id', $company)->where('a.entity_type', 'work_order')->where('a.entity_id', $id)
            ->selectRaw("a.id, 'event' as kind, regexp_replace(a.event_type, '^work_order\\.', '') as event_type, a.occurred_at, a.actor_user_id, a.actor_type, null::varchar as transition_code, null::varchar as from_status, null::varchar as to_status, a.reason, null::text as note, null::varchar as waiting_reason, null::varchar as outcome, a.changes, a.restricted_changes, a.request_id, 1 as rank");

        $query = DB::query()->fromSub($statuses->unionAll($events), 'e')
            ->leftJoin('users as actor', 'actor.id', '=', 'e.actor_user_id')
            ->select('e.*', 'actor.name as actor_name');

        return CursorResponse::slice($query, self::ORDER, $page, $company.'|history|'.$id);
    }
}
