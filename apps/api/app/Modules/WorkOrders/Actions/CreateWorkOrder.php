<?php

namespace App\Modules\WorkOrders\Actions;

use App\Modules\Audit\Actions\RecordAuditEvent;
use App\Modules\Catalog\Models\Service;
use App\Modules\Customers\Models\Customer;
use App\Modules\Customers\Models\CustomerAddress;
use App\Modules\Customers\Models\CustomerAsset;
use App\Modules\Customers\Models\CustomerContact;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Rbac\PermissionChecker;
use App\Modules\Tenancy\Actions\NextCounterValue;
use App\Modules\Tenancy\Idempotency\IdempotentOutcome;
use App\Modules\Tenancy\Idempotency\IdempotentResponse;
use App\Modules\Tenancy\Idempotency\RequestFingerprint;
use App\Modules\Tenancy\Idempotency\RunIdempotently;
use App\Modules\Tenancy\Models\Company;
use App\Modules\Tenancy\TenantContext;
use App\Modules\WorkOrders\Http\Resources\WorkOrderPresenter;
use App\Modules\WorkOrders\Models\WorkOrder;
use App\Modules\WorkOrders\Queries\WorkOrderLookup;
use App\Modules\WorkOrders\Support\OrderReferences;
use App\Support\Http\InstantRule;
use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

/**
 * Creates an order (US-WO-01, US-WO-07, BR-WO-01, BR-WO-03, BR-WO-04, BR-WO-10, BR-WO-16). It is always `open`, without technician or date
 * assigning and scheduling are later actions. One transaction, which is the one of the idempotency key:
 *
 *  1. the key (RunIdempotently): a repeat with the same body answers with the first answer, another body is 422;
 *  2. the customer, locked in SHARED mode, and the service, and the references of the body (the global lock order: the order of locks is customer, then
 *     order, then link, then profile). A customer archived at the same moment is either counted by the archive (the order is committed first)
 *     or refused here with 422 (the archive committed first);
 *  3. the number, as the LAST step before the insert (data-model.md 5.1), so the lock of the counter is the shortest one;
 *  4. the order, the audit event `work_order.created`, and the body that the key will keep for 24 hours.
 *
 * The body kept by the key is the detail as the creator reads it: the fields that his role does not see are not in the detail, so
 * nothing in it can be read by anyone but those who could read the order (the key is scoped to the user, and the Dispatcher, the
 * Administrator and the Owner, the only roles that create, read the same order).
 */
final class CreateWorkOrder
{
    public function __construct(
        private readonly TenantContext $tenant,
        private readonly OrderReferences $references,
        private readonly NextCounterValue $counter,
        private readonly RunIdempotently $idempotently,
        private readonly RecordAuditEvent $audit,
        private readonly WorkOrderLookup $lookup,
        private readonly PermissionChecker $permissions,
    ) {}

    /**
     * @param  array<string, mixed>  $data  the validated body
     *
     * @throws ValidationException 422 on a reference that cannot be used, a deadline in the past
     */
    public function handle(User $actor, array $data, string $idempotencyKey): IdempotentOutcome
    {
        $due = isset($data['due_at']) ? InstantRule::parse((string) $data['due_at']) : null;

        return $this->idempotently->handle(
            'createWorkOrder',
            $idempotencyKey,
            RequestFingerprint::of([
                'customer_id' => $data['customer_id'],
                'address_id' => $data['address_id'],
                'service_id' => $data['service_id'],
                'description' => $data['description'],
                'contact_id' => $data['contact_id'] ?? null,
                'asset_id' => $data['asset_id'] ?? null,
                'priority' => $data['priority'] ?? 'normal',
                'due_at' => $due?->format('Y-m-d\TH:i:s.u\Z'),
                'estimated_duration_minutes' => $data['estimated_duration_minutes'] ?? null,
            ]),
            fn (): IdempotentResponse => $this->create($actor, $data, $due),
        );
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function create(User $actor, array $data, ?CarbonImmutable $due): IdempotentResponse
    {
        // One instant for the whole creation: the deadline is compared with it and `created_at` is it, so `due_at >= created_at` of the
        // database cannot fail by a few microseconds
        $now = CarbonImmutable::now();

        // Every reference is checked and the failures come together, so that the form shows all of them at once; what depends on the customer
        // (address, contact, equipment) can only be checked when there is a customer to look in
        $errors = [];
        $check = function (callable $reference) use (&$errors): mixed {
            try {
                return $reference();
            } catch (ValidationException $e) {
                $errors = [...$errors, ...$e->errors()];

                return null;
            }
        };

        /** @var Customer|null $customer */
        $customer = $check(fn () => $this->references->lockCustomer((string) $data['customer_id']));
        /** @var Service|null $service */
        $service = $check(fn () => $this->references->service((string) $data['service_id']));
        /** @var CustomerAddress|null $address */
        $address = $customer === null ? null : $check(fn () => $this->references->address($customer, (string) $data['address_id']));
        /** @var CustomerContact|null $contact */
        $contact = $customer === null ? null : (isset($data['contact_id']) ? $check(fn () => $this->references->contact($customer, (string) $data['contact_id'])) : $this->references->primaryContact($customer));
        /** @var CustomerAsset|null $asset */
        $asset = $customer === null || ! isset($data['asset_id']) ? null : $check(fn () => $this->references->asset($customer, (string) $data['asset_id']));

        if ($due !== null && $due->lessThan($now)) {
            $errors['due_at'] = ['date_before_created'];
        }
        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
        assert($customer !== null && $service !== null && $address !== null);

        $seq = ($this->counter)();

        $order = new WorkOrder([
            'number_seq' => $seq,
            'number_year' => (int) $now->setTimezone($this->zone())->format('Y'),
            'customer_id' => $customer->getKey(),
            'address_id' => $address->getKey(),
            'contact_id' => $contact?->getKey(),
            'asset_id' => $asset?->getKey(),
            'service_id' => $service->getKey(),
            'priority' => $data['priority'] ?? 'normal',
            'description' => $data['description'],
            // BR-SVC-05: copied now, and never recopied when the catalog changes
            'estimated_duration_minutes' => $data['estimated_duration_minutes'] ?? $service->estimated_duration_minutes,
            'due_at' => $due,
            'created_by' => $this->tenant->userId(),
        ]);
        $order->forceFill(['status' => 'open', 'source' => 'staff', 'status_changed_at' => $now, 'created_at' => $now, 'updated_at' => $now]);
        $order->save();

        $this->audit->handle('work_order.created', (string) $order->getKey(), [
            'status' => ['old' => null, 'new' => 'open'],
            'customer_id' => ['old' => null, 'new' => $customer->getKey()],
            'service_id' => ['old' => null, 'new' => $service->getKey()],
            'priority' => ['old' => null, 'new' => $order->priority],
            'due_at' => ['old' => null, 'new' => $due?->format('Y-m-d\TH:i:s\Z')],
        ], occurredAt: $now);

        $detail = $this->lookup->find((string) $order->getKey(), $actor);

        return new IdempotentResponse(201, ['data' => WorkOrderPresenter::for($actor, $this->permissions)->detail($detail)], 'work_order', (string) $order->getKey());
    }

    /** The time zone of the company: the year of the number is the one of the creation THERE (BR-WO-03). */
    private function zone(): string
    {
        return (string) (Company::query()->whereKey($this->tenant->id())->value('timezone') ?? 'UTC');
    }
}
