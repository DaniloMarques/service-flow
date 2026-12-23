<?php

namespace App\Modules\WorkOrders\Http\Resources;

use App\Modules\Identity\Models\User;
use App\Modules\Identity\Rbac\PermissionChecker;
use App\Modules\WorkOrders\Models\WorkOrder;
use App\Modules\WorkOrders\Support\Overdue;
use App\Modules\WorkOrders\Support\Workflow;
use App\Support\Http\Instant;
use Carbon\CarbonImmutable;

/**
 * An order as the contract writes it (WorkOrderSummary, WorkOrder). It reads the row made by `WorkOrderQuery` and nothing else: the
 * customer of the order is built here from the four columns the contract gives every role (id, name, type, phone), never from the model of the
 * customer, so the document (not even masked), the internal notes and the e-mail of the customer cannot reach any answer by a field that
 * someone added to the model later (BR-PER-06, BR-CUS-14). The only difference between the roles is the e-mail of the contact, which
 * stays with whoever may see customers. No financial field exists on an order; the price of the service is never on the order (contract).
 *
 * `allowed_actions` is what the status, the matrix of the workflow and the permissions of the user allow (`Workflow`): for the Technician the order
 * is already one of his (the query hides the others), so it is also what he may do with it.
 *
 * `is_overdue` and `completed_late` are measured against the one instant of the presenter, so a list is consistent with itself.
 */
final class WorkOrderPresenter
{
    /** @param  list<string>  $held  the permissions of the user that `allowed_actions` depends on (`Workflow::permissionCodes`) */
    private function __construct(
        private readonly array $held,
        private readonly bool $seesContactEmail,
        private readonly CarbonImmutable $now,
    ) {}

    public static function for(User $actor, PermissionChecker $permissions): self
    {
        $held = array_values(array_filter(Workflow::permissionCodes(), fn (string $code): bool => $permissions->allows($actor, $code)));

        return new self($held, $permissions->allows($actor, 'customers.view'), CarbonImmutable::now());
    }

    /** @return array<string, mixed> */
    public function summary(WorkOrder $order): array
    {
        return [
            'id' => (string) $order->getKey(),
            'number' => $order->number,
            'status' => $order->status,
            'priority' => $order->priority,
            'customer' => [
                'id' => $order->customer_id,
                'name' => (string) $order->getAttribute('customer_name'),
                'type' => (string) $order->getAttribute('customer_type'),
            ],
            'service' => ['id' => $order->service_id, 'name' => (string) $order->getAttribute('service_name')],
            'technician' => $order->technician_id === null ? null : ['id' => $order->technician_id, 'name' => (string) $order->getAttribute('technician_name')],
            'address' => [
                'street' => (string) $order->getAttribute('address_street'),
                'number' => $order->getAttribute('address_number'),
                'district' => $order->getAttribute('address_district'),
                'city' => (string) $order->getAttribute('address_city'),
                'state' => (string) $order->getAttribute('address_state'),
            ],
            'scheduled_at' => Instant::formatOrNull($order->scheduled_at),
            'estimated_duration_minutes' => $order->estimated_duration_minutes,
            'due_at' => Instant::formatOrNull($order->due_at),
            'is_overdue' => $this->isOverdue($order),
            'completed_late' => $order->completed_at === null || $order->due_at === null ? null : $order->completed_at->greaterThan($order->due_at),
            'waiting_reason' => $order->waiting_reason,
            'status_changed_at' => Instant::format($order->status_changed_at),
            'created_at' => Instant::format($order->created_at),
            'allowed_actions' => Workflow::allowedActions($order->status, $this->held),
        ];
    }

    /**
     * A row of the history of a technician: the summary and the vínculo (`relation`) the technician had with the order.
     *
     * @return array<string, mixed>
     */
    public function technicianItem(WorkOrder $order): array
    {
        return [...$this->summary($order), 'relation' => $order->getAttribute('is_current') ? 'current' : 'previous'];
    }

    /** @return array<string, mixed> */
    public function detail(WorkOrder $order): array
    {
        $summary = $this->summary($order);

        return [
            ...$summary,
            'customer' => [...$summary['customer'], 'phone' => $order->getAttribute('customer_phone')],
            'service' => [...$summary['service'], 'description' => $order->getAttribute('service_description'), 'instructions' => $order->getAttribute('service_instructions')],
            'address' => [
                ...$summary['address'],
                'id' => $order->address_id,
                'label' => (string) $order->getAttribute('address_label'),
                'complement' => $order->getAttribute('address_complement'),
                'postal_code' => (string) $order->getAttribute('address_postal_code'),
                'country' => (string) $order->getAttribute('address_country'),
                'access_notes' => $order->getAttribute('address_access_notes'),
            ],
            'description' => $order->description,
            'source' => $order->source,
            'contact' => $order->contact_id === null ? null : $this->contact($order),
            'asset' => $order->asset_id === null ? null : [
                'id' => $order->asset_id,
                'asset_type' => (string) $order->getAttribute('asset_type'),
                'brand' => $order->getAttribute('asset_brand'),
                'model' => $order->getAttribute('asset_model'),
                'serial_number' => $order->getAttribute('asset_serial_number'),
            ],
            'waiting_note' => $order->waiting_note,
            'result_summary' => $order->result_summary,
            'outcome' => $order->outcome,
            'first_started_at' => Instant::formatOrNull($order->first_started_at),
            'completed_at' => Instant::formatOrNull($order->completed_at),
            'closed_at' => Instant::formatOrNull($order->closed_at),
            'cancelled_at' => Instant::formatOrNull($order->cancelled_at),
            'cancellation_reason' => $order->cancelled_at === null ? null : $order->getAttribute('cancellation_reason'),
            'created_by' => ['id' => $order->created_by, 'name' => (string) $order->getAttribute('created_by_name')],
            'closed_by' => $this->person($order, 'closed_by'),
            'cancelled_by' => $this->person($order, 'cancelled_by'),
            'reopen_count' => $order->reopen_count,
            'reschedule_count' => $order->reschedule_count,
            'counts' => [
                'comments' => (int) $order->getAttribute('comments_count'),
                'attachments' => (int) $order->getAttribute('attachments_count'),
                'materials' => (int) $order->getAttribute('materials_count'),
            ],
        ];
    }

    private function isOverdue(WorkOrder $order): bool
    {
        return Overdue::is($order->status, $order->due_at, $this->now);
    }

    /** @return array<string, mixed> */
    private function contact(WorkOrder $order): array
    {
        $contact = [
            'id' => $order->contact_id,
            'name' => (string) $order->getAttribute('contact_name'),
            'role_title' => $order->getAttribute('contact_role_title'),
            'phone' => $order->getAttribute('contact_phone'),
        ];

        // The contract omits the e-mail for the Technician (BR-PER-06): the key is not there, not null
        return $this->seesContactEmail ? [...$contact, 'email' => $order->getAttribute('contact_email')] : $contact;
    }

    /** @return array{id: string, name: string}|null */
    private function person(WorkOrder $order, string $column): ?array
    {
        $id = $order->getAttribute($column);

        return $id === null ? null : ['id' => (string) $id, 'name' => (string) $order->getAttribute($column.'_name')];
    }
}
