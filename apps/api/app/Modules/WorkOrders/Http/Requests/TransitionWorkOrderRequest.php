<?php

namespace App\Modules\WorkOrders\Http\Requests;

use App\Modules\WorkOrders\Support\Workflow;
use App\Modules\WorkOrders\Support\WorkOrderStatuses;
use App\Support\Http\ApiRequest;
use App\Support\Http\InstantRule;

/**
 * The body of `POST /work-orders/{id}/transitions` (TransitionRequest of the contract): a closed `oneOf` by `action`. Only the SHAPE is checked
 * here (the action and the status exist, the fields the action takes have the right type, the choices are from the enum, no text is longer
 * than the maximum); what is required, how short a text may be and a date in the past are checked by the Action AFTER the state of the order, so a
 * well formed request for a transition the order cannot make is a 409 and not a 422 (auth-authz.md 11, conventions.md 6.7). A field that the
 * action does not take is a 422 `field_not_allowed`.
 */
class TransitionWorkOrderRequest extends ApiRequest
{
    private const TEXT = ['sometimes', 'nullable', 'string', 'max:1000'];

    /** @return array<string, list<mixed>> */
    public function rules(): array
    {
        return [
            'action' => ['required', 'string', 'in:'.implode(',', Workflow::actions())],
            'expected_status' => ['required', 'string', 'in:'.implode(',', WorkOrderStatuses::ALL)],
            ...$this->fieldsOf($this->json('action')),
        ];
    }

    /** @return array<string, list<mixed>> */
    private function fieldsOf(mixed $action): array
    {
        $at = ['bail', 'sometimes', 'nullable', 'string', InstantRule::rule(...)];
        $duration = ['sometimes', 'nullable', 'integer', 'between:5,1440'];

        return match ($action) {
            'assign' => ['technician_id' => ['sometimes', 'nullable', 'uuid']],
            'schedule' => ['scheduled_at' => $at, 'estimated_duration_minutes' => $duration],
            'reschedule_visit' => ['scheduled_at' => $at, 'reason' => self::TEXT, 'estimated_duration_minutes' => $duration],
            'unassign', 'unschedule', 'reopen', 'cancel' => ['reason' => self::TEXT],
            'pause' => ['waiting_reason' => ['sometimes', 'nullable', 'string', 'in:awaiting_customer,awaiting_parts,awaiting_access,awaiting_approval,other'], 'note' => self::TEXT],
            'complete' => ['result_summary' => ['sometimes', 'nullable', 'string', 'max:5000'], 'outcome' => ['sometimes', 'nullable', 'string', 'in:resolved,partially_resolved,unresolved']],
            'close' => ['note' => self::TEXT],
            default => [],
        };
    }
}
