<?php

namespace App\Modules\WorkOrders\Http\Resources;

use App\Modules\Identity\Models\User;
use App\Modules\Identity\Rbac\PermissionChecker;
use App\Support\Http\Instant;

/**
 * A row of the timeline as the contract writes it (`HistoryEntry`). `changes` is `field => {old, new}` and carries no document, e-mail or phone
 * (they were reduced to `{changed: true}` when the event was recorded, BR-AUD-04). The financial differences (`restricted_changes`: the cost of a
 * material) are added only for whoever holds `finance.view`; for the others the column is never read into the answer, so the event is there and
 * its value is not (BR-AUD-05).
 */
final class TimelinePresenter
{
    /** @param  array<string, string>  $technicianNames  id of the profile => name */
    private function __construct(private readonly bool $seesFinance, private readonly array $technicianNames) {}

    /** @param  array<string, string>  $technicianNames */
    public static function for(User $actor, PermissionChecker $permissions, array $technicianNames = []): self
    {
        return new self($permissions->allows($actor, 'finance.view'), $technicianNames);
    }

    /** @return array<string, mixed> */
    public function entry(\stdClass $row): array
    {
        $isSystem = $row->actor_type === 'system' || $row->actor_user_id === null;

        return [
            'id' => (string) $row->id,
            'kind' => (string) $row->kind,
            'event_type' => (string) $row->event_type,
            'occurred_at' => Instant::format($row->occurred_at),
            'actor' => $isSystem ? null : ['id' => (string) $row->actor_user_id, 'name' => (string) ($row->actor_name ?? ''), 'type' => (string) $row->actor_type],
            'transition_code' => $row->transition_code,
            'from_status' => $row->from_status,
            'to_status' => $row->to_status,
            'reason' => $row->reason,
            'note' => $row->note,
            'waiting_reason' => $row->waiting_reason,
            'outcome' => $row->outcome,
            'changes' => $this->changes($row),
            'request_id' => $row->request_id,
        ];
    }

    private function changes(\stdClass $row): ?\stdClass
    {
        $changes = is_string($row->changes) ? json_decode($row->changes, true) : null;
        if ($this->seesFinance && is_string($row->restricted_changes)) {
            $changes = [...(is_array($changes) ? $changes : []), ...(array) json_decode($row->restricted_changes, true)];
        }

        if (is_array($changes['technician_id'] ?? null)) {
            foreach (['old', 'new'] as $side) {
                $id = $changes['technician_id'][$side] ?? null;
                $changes['technician_id'][$side.'_name'] = is_string($id) ? ($this->technicianNames[$id] ?? null) : null;
            }
        }

        return is_array($changes) && $changes !== [] ? (object) $changes : null;
    }
}
