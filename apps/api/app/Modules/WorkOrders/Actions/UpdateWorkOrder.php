<?php

namespace App\Modules\WorkOrders\Actions;

use App\Modules\Audit\Actions\RecordAuditEvent;
use App\Modules\Customers\Models\Customer;
use App\Modules\Identity\Models\User;
use App\Modules\WorkOrders\Models\WorkOrder;
use App\Modules\WorkOrders\Queries\WorkOrderLookup;
use App\Modules\WorkOrders\Support\EditableFields;
use App\Modules\WorkOrders\Support\OrderReferences;
use App\Modules\WorkOrders\Support\WorkOrderStatuses;
use App\Support\Http\InstantRule;
use App\Support\Http\ProblemException;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Edits the fields of an order that its status allows (US-WO-06, US-WO-07, BR-WO-30, BR-WO-25, E03). Never the status, the technician, the
 * dates of the visit, the duration, the number, the origin or the authorship: the request does not accept them. The last write wins in the MVP
 * (BR-WO-32): no version, no `If-Match`; each change records what it replaced.
 *
 *  - `closed` and `cancelled`: 409 `work_order_locked`, whatever the body (BR-WO-31);
 *  - a field that the status does not allow, among the ones that CHANGE: 409 `field_not_editable` with the list (`EditableFields`). A field sent
 *    with the value it already has is not a change, so a form that sends everything is not refused for what it did not touch;
 *  - changing the customer (only in `open`) clears the contact and the equipment and needs the address in the same request;
 *  - the new references are checked as in the creation (same customer, not archived, 422); a service that is archived or inactive is refused only
 *    when it is the one being CHANGED TO: an order keeps the service it was made with (BR-SVC-04);
 *  - the deadline of a change is `>= created_at` (BR-WO-16), `null` removes it; changing the priority does not touch it.
 *
 * Locks, the global lock order: the customer in shared mode (the current one, and the new one when it changes) BEFORE the order, because the
 * parts of a customer and its archive take the customer first. The order is read once without a lock to know which customer to take, and read
 * again with the lock; if its customer changed in between (another edit moved it), the new one is locked too, which cannot deadlock with the
 * archive (it never waits for an order).
 */
final class UpdateWorkOrder
{
    public function __construct(
        private readonly OrderReferences $references,
        private readonly WorkOrderLookup $lookup,
        private readonly RecordAuditEvent $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $data  the validated body, at least one field
     *
     * @throws ProblemException 404, 409 `work_order_locked` or `field_not_editable`
     * @throws ValidationException 422 on a reference that cannot be used, or a deadline before the order existed
     */
    public function handle(User $actor, string $workOrderId, array $data): WorkOrder
    {
        DB::transaction(function () use ($workOrderId, $data): void {
            $peek = WorkOrder::query()->whereKey($workOrderId)->first() ?? throw new ProblemException('not_found');

            // Nothing is locked for an order that is read only anyway: the answer is the 409, not the state of its customer
            $customers = WorkOrderStatuses::isLocked($peek->status) ? [] : $this->lockCustomers($peek, $data);
            $order = $this->lookup->lock($workOrderId);

            if (WorkOrderStatuses::isLocked($order->status)) {
                throw new ProblemException('work_order_locked', ['current_status' => $order->status]);
            }
            if (! isset($customers[$order->customer_id])) {
                $customers[$order->customer_id] = $this->references->lockCustomer($order->customer_id);
            }

            $changes = $this->changes($order, $data);
            $refused = EditableFields::refused($order->status, array_keys($changes));
            if ($refused !== []) {
                throw new ProblemException('field_not_editable', ['current_status' => $order->status, 'fields' => $refused]);
            }

            if ($changes === []) {
                return;
            }

            $this->apply($order, $changes, $customers);
        });

        return $this->lookup->find($workOrderId, $actor);
    }

    /**
     * The customers to lock in shared mode: the one of the order and the one it is going to, in the order of their ids so that two edits
     * never wait for each other. A customer that is archived is a 422 only when it is the destination.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, Customer> by id
     */
    private function lockCustomers(WorkOrder $order, array $data): array
    {
        $locked = [];
        $target = isset($data['customer_id']) ? strtolower((string) $data['customer_id']) : null;
        $ids = array_unique(array_filter([$order->customer_id, $target]));
        sort($ids);

        foreach ($ids as $id) {
            $locked[$id] = $this->references->lockCustomer($id);
        }

        return $locked;
    }

    /**
     * The fields whose value would change, as old => new, in the form the database keeps them (ids lower case, instants in UTC).
     *
     * @param  array<string, mixed>  $data
     * @return array<string, array{old: mixed, new: mixed}>
     */
    private function changes(WorkOrder $order, array $data): array
    {
        $changes = [];
        $same = fn (mixed $old, mixed $new): bool => $old === $new;

        $moves = array_key_exists('customer_id', $data) && ! $same($order->customer_id, strtolower((string) $data['customer_id']));

        foreach (['customer_id', 'address_id', 'contact_id', 'asset_id', 'service_id'] as $field) {
            if (! array_key_exists($field, $data)) {
                continue;
            }
            $new = $data[$field] === null ? null : strtolower((string) $data[$field]);
            // With a new customer, whatever the request names for the address, contact or equipment must be one of THE NEW customer, even the
            // id that the order already has (it belongs to the old one): so it is checked as a change
            $moved = $moves && in_array($field, ['address_id', 'contact_id', 'asset_id'], true);
            if (! $same($order->{$field}, $new) || ($moved && $new !== null)) {
                $changes[$field] = ['old' => $order->{$field}, 'new' => $new];
            }
        }
        foreach (['description', 'priority'] as $field) {
            if (array_key_exists($field, $data) && ! $same($order->{$field}, $data[$field])) {
                $changes[$field] = ['old' => $order->{$field}, 'new' => $data[$field]];
            }
        }
        if (array_key_exists('due_at', $data)) {
            $new = $data['due_at'] === null ? null : InstantRule::parse((string) $data['due_at']);
            $instant = fn (mixed $value): ?string => $value === null ? null : CarbonImmutable::parse($value)->utc()->format('Y-m-d\TH:i:s.u');
            if ($instant($order->due_at) !== $instant($new)) {
                $changes['due_at'] = ['old' => $order->due_at, 'new' => $new];
            }
        }

        return $changes;
    }

    /**
     * @param  array<string, array{old: mixed, new: mixed}>  $changes
     * @param  array<string, Customer>  $customers  the locked customers by id
     */
    private function apply(WorkOrder $order, array $changes, array $customers): void
    {
        $before = $order->only(['customer_id', 'address_id', 'contact_id', 'asset_id', 'service_id', 'description', 'priority', 'due_at']);
        $customer = $customers[$changes['customer_id']['new'] ?? $order->customer_id];
        $moves = isset($changes['customer_id']);

        $values = [];
        if ($moves) {
            // A new customer: the address has to be named again, and the contact and equipment of the old one are not the new one's (BR-WO-30)
            if (! isset($changes['address_id'])) {
                throw ValidationException::withMessages(['address_id' => ['required']]);
            }
            $values['customer_id'] = $customer->getKey();
            $values['contact_id'] = null;
            $values['asset_id'] = null;
        }
        if (isset($changes['address_id'])) {
            $values['address_id'] = $this->references->address($customer, $changes['address_id']['new'])->getKey();
        }
        if (isset($changes['contact_id'])) {
            $values['contact_id'] = $changes['contact_id']['new'] === null ? null : $this->references->contact($customer, $changes['contact_id']['new'])->getKey();
        }
        if (isset($changes['asset_id'])) {
            $values['asset_id'] = $changes['asset_id']['new'] === null ? null : $this->references->asset($customer, $changes['asset_id']['new'])->getKey();
        }
        if (isset($changes['service_id'])) {
            $values['service_id'] = $this->references->service($changes['service_id']['new'])->getKey();
        }
        foreach (['description', 'priority'] as $field) {
            if (isset($changes[$field])) {
                $values[$field] = $changes[$field]['new'];
            }
        }
        if (isset($changes['due_at'])) {
            /** @var CarbonImmutable|null $due */
            $due = $changes['due_at']['new'];
            if ($due !== null && $due->lessThan($order->created_at)) {
                throw ValidationException::withMessages(['due_at' => ['date_before_created']]);
            }
            $values['due_at'] = $due;
        }

        $order->forceFill($values)->save();

        $this->record($order, $before, $values);
    }

    /**
     * The events of the change: `priority_changed` and `due_at_changed` for those two fields, `field_updated` (before and after) for the rest.
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $values  what was written
     */
    private function record(WorkOrder $order, array $before, array $values): void
    {
        $id = (string) $order->getKey();
        $iso = fn (mixed $value): ?string => $value === null ? null : CarbonImmutable::parse($value)->utc()->format('Y-m-d\TH:i:s\Z');
        $generic = [];

        foreach ($values as $field => $new) {
            $old = $before[$field] ?? null;
            if ($field === 'priority') {
                $this->audit->handle('work_order.priority_changed', $id, ['priority' => ['old' => $old, 'new' => $new]]);
            } elseif ($field === 'due_at') {
                $this->audit->handle('work_order.due_at_changed', $id, ['due_at' => ['old' => $iso($old), 'new' => $iso($new)]]);
            } else {
                $generic[$field] = ['old' => $old, 'new' => $new];
            }
        }

        if ($generic !== []) {
            $this->audit->handle('work_order.field_updated', $id, $generic);
        }
    }
}
