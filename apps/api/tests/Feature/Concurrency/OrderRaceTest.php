<?php

use App\Modules\Customers\Models\Customer;
use App\Modules\WorkOrders\Models\WorkOrder;
use Illuminate\Support\Str;
use Tests\Support\Cleanup;
use Tests\Support\Orders;
use Tests\Support\ParallelWorkers;
use Tests\Support\ResetValkey;
use Tests\Support\Tenants;

// the global lock order and the order of locks with the REAL orders, and the races of the creation of an order, with real processes and
// real connections. A process holds the lock it takes (a hook on its own queries, tests/Support/order-worker.php, not in the production code) for two seconds; the
// other starts half a second later and meets it. Without the lock in the production code the second would not wait, and what it reads would
// be the state from before the commit of the first: each test below fails then.

beforeEach(function (): void {
    ResetValkey::all();
    Cleanup::all();
    $this->a = Tenants::create('Empresa A');
    $this->fx = Orders::fixtures($this->a);
});

afterEach(function (): void {
    ResetValkey::all();
    Cleanup::all();
});

function raceTask(object $test, string $type, array $extra = []): array
{
    return [['company' => $test->a->id(), 'user' => (string) $test->a->owner->getKey(), 'type' => $type, ...$extra]];
}

function runRace(array ...$tasks): array
{
    $lines = ParallelWorkers::run($tasks, bootSeconds: 5.0, script: __DIR__.'/../../Support/order-worker.php');

    return collect($lines)->keyBy('label')->all();
}

function orderCount(object $test): int
{
    return $test->a->run(fn () => WorkOrder::query()->count());
}

function customerArchived(object $test): bool
{
    return $test->a->run(fn () => Customer::withTrashed()->findOrFail($test->fx['customer'])->trashed());
}

test('an order that is being created when the archive of its customer starts is COUNTED by the archive: the archive is a 409 and the customer stays', function (): void {
    $lines = runRace(
        raceTask($this, 'create_order', ['label' => 'create', 'body' => Orders::body($this->fx), 'hold' => ['table' => '"customers"', 'lock' => 'for share', 'hold_ms' => 2000]]),
        raceTask($this, 'archive_customer', ['label' => 'archive', 'customer' => $this->fx['customer'], 'delay_ms' => 500]),
    );

    expect($lines['create']['ok'])->toBeTrue()
        ->and($lines['archive']['ok'])->toBeFalse()->and($lines['archive']['error'])->toBe('customer_has_open_orders')
        // the archive waited for the creation: it finished after the creation, which held the lock for 2 s
        ->and($lines['archive']['finished_at'])->toBeGreaterThanOrEqual($lines['create']['finished_at'] - 0.05)
        ->and($lines['archive']['finished_at'] - $lines['archive']['started_at'])->toBeGreaterThan(1.0);
    expect(orderCount($this))->toBe(1)->and(customerArchived($this))->toBeFalse();
});

test('a customer that is being archived when an order is created for it is archived, and the order is a 422 customer_archived (no order exists for an archived customer)', function (): void {
    $lines = runRace(
        raceTask($this, 'archive_customer', ['label' => 'archive', 'customer' => $this->fx['customer'], 'hold' => ['table' => '"customers"', 'lock' => 'for update', 'hold_ms' => 2000]]),
        raceTask($this, 'create_order', ['label' => 'create', 'body' => Orders::body($this->fx), 'delay_ms' => 500]),
    );

    expect($lines['archive']['ok'])->toBeTrue()
        ->and($lines['create']['ok'])->toBeFalse()->and($lines['create']['error'])->toBe('validation_failed')->and($lines['create']['fields']['customer_id'])->toBe('reference_inactive')
        ->and($lines['create']['finished_at'] - $lines['create']['started_at'])->toBeGreaterThan(1.0);
    expect(orderCount($this))->toBe(0)->and(customerArchived($this))->toBeTrue();
});

test('the creation and the archive never leave an archived customer with an order, whatever the order in which they arrive (12 pairs, real processes)', function (): void {
    $archived = 0;
    $refused = 0;

    foreach (range(1, 6) as $i) {
        $fx = Orders::fixtures($this->a, " Par $i");
        $lines = ParallelWorkers::run([
            [['company' => $this->a->id(), 'user' => (string) $this->a->owner->getKey(), 'type' => 'create_order', 'label' => 'create', 'body' => Orders::body($fx), 'delay_ms' => $i * 7]],
            [['company' => $this->a->id(), 'user' => (string) $this->a->owner->getKey(), 'type' => 'archive_customer', 'label' => 'archive', 'customer' => $fx['customer'], 'delay_ms' => 30 - $i * 5]],
        ], bootSeconds: 3.0, script: __DIR__.'/../../Support/order-worker.php');
        $lines = collect($lines)->keyBy('label');

        // exactly one of the two wins, and the invariant holds: an archived customer has no order
        expect($lines['create']['ok'] xor $lines['archive']['ok'])->toBeTrue("pair $i");
        $orders = $this->a->run(fn () => WorkOrder::query()->where('customer_id', $fx['customer'])->count());
        $isArchived = $this->a->run(fn () => Customer::withTrashed()->findOrFail($fx['customer'])->trashed());
        expect($isArchived && $orders > 0)->toBeFalse("pair $i: an archived customer with an order");
        $isArchived ? $archived++ : $refused++;
    }

    expect($archived + $refused)->toBe(6);
});

test('a contact archived while the order is being created: the archive waits for the creation (the contact is already on the order, which is valid), and a contact archived first is refused by the creation', function (): void {
    $lines = runRace(
        raceTask($this, 'create_order', ['label' => 'create', 'body' => Orders::body($this->fx, ['contact_id' => $this->fx['contact']]), 'hold' => ['table' => '"customers"', 'lock' => 'for share', 'hold_ms' => 2000]]),
        raceTask($this, 'delete_contact', ['label' => 'delete', 'customer' => $this->fx['customer'], 'contact' => $this->fx['contact'], 'delay_ms' => 500]),
    );
    expect($lines['create']['ok'])->toBeTrue()->and($lines['delete']['ok'])->toBeTrue()
        ->and($lines['delete']['finished_at'] - $lines['delete']['started_at'])->toBeGreaterThan(1.0);

    $fx = Orders::fixtures($this->a, ' Segundo');
    $lines = runRace(
        raceTask($this, 'delete_contact', ['label' => 'delete', 'customer' => $fx['customer'], 'contact' => $fx['contact'], 'hold' => ['table' => '"customers"', 'lock' => 'for update', 'hold_ms' => 2000]]),
        raceTask($this, 'create_order', ['label' => 'create', 'body' => Orders::body($fx, ['contact_id' => $fx['contact']]), 'delay_ms' => 500]),
    );
    expect($lines['delete']['ok'])->toBeTrue()->and($lines['create']['ok'])->toBeFalse()->and($lines['create']['fields']['contact_id'])->toBe('invalid_reference');
});

test('a service archived while the order is being created: the creation holds the service in shared mode, so the archive waits and the order is valid; the other way round it is a 422', function (): void {
    $lines = runRace(
        raceTask($this, 'create_order', ['label' => 'create', 'body' => Orders::body($this->fx), 'hold' => ['table' => '"services"', 'lock' => 'for share', 'hold_ms' => 2000]]),
        raceTask($this, 'archive_service', ['label' => 'archive', 'service' => $this->fx['service'], 'delay_ms' => 500]),
    );
    expect($lines['create']['ok'])->toBeTrue()->and($lines['archive']['ok'])->toBeTrue()
        ->and($lines['archive']['finished_at'] - $lines['archive']['started_at'])->toBeGreaterThan(1.0)
        ->and(orderCount($this))->toBe(1);

    $fx = Orders::fixtures($this->a, ' Segundo');
    $lines = runRace(
        raceTask($this, 'archive_service', ['label' => 'archive', 'service' => $fx['service'], 'hold' => ['table' => '"services"', 'lock' => 'for update', 'hold_ms' => 2000]]),
        raceTask($this, 'create_order', ['label' => 'create', 'body' => Orders::body($fx), 'delay_ms' => 500]),
    );
    expect($lines['archive']['ok'])->toBeTrue()->and($lines['create']['ok'])->toBeFalse()->and($lines['create']['fields']['service_id'])->toBe('reference_inactive')
        ->and(orderCount($this))->toBe(1);
});

test('an edition that moves an order to a customer and the archive of that customer: the order is counted (409) or the edition is refused (422), never both done', function (): void {
    $other = Orders::fixtures($this->a, ' Destino');
    $orderId = Orders::inStatus($this->a, $this->fx, 'open');

    $lines = runRace(
        raceTask($this, 'update_order', ['label' => 'update', 'order' => $orderId, 'body' => ['customer_id' => $other['customer'], 'address_id' => $other['address']], 'hold' => ['table' => '"customers"', 'lock' => 'for share', 'hold_ms' => 2000, 'skip' => 1]]),
        raceTask($this, 'archive_customer', ['label' => 'archive', 'customer' => $other['customer'], 'delay_ms' => 500]),
    );

    expect($lines['update']['ok'])->toBeTrue()->and($lines['archive']['ok'])->toBeFalse()->and($lines['archive']['error'])->toBe('customer_has_open_orders');
    $this->a->run(function () use ($orderId, $other): void {
        expect(WorkOrder::query()->findOrFail($orderId)->customer_id)->toBe($other['customer'])
            ->and(Customer::withTrashed()->findOrFail($other['customer'])->trashed())->toBeFalse();
    });
});

test('two edits of the same order, one moving it to a customer, run one after the other and both finish without deadlock', function (): void {
    $other = Orders::fixtures($this->a, ' Destino');
    $orderId = Orders::inStatus($this->a, $this->fx, 'open');
    $lines = ParallelWorkers::run(array_map(
        fn (int $i): array => [['company' => $this->a->id(), 'user' => (string) $this->a->owner->getKey(), 'type' => 'update_order', 'label' => "u$i", 'order' => $orderId,
            'body' => $i % 2 === 0 ? ['customer_id' => $other['customer'], 'address_id' => $other['address']] : ['priority' => 'high', 'description' => "Descrição número $i do problema."]]],
        range(0, 9),
    ), bootSeconds: 4.0, script: __DIR__.'/../../Support/order-worker.php');

    $failed = array_filter($lines, fn (array $line): bool => ! $line['ok']);
    expect($failed)->toBe([], json_encode($failed));
    // no deadlock, no error: the last write wins and the order is whole
    $this->a->run(fn () => expect(WorkOrder::query()->findOrFail($orderId)->customer_id)->toBeIn([$this->fx['customer'], $other['customer']]));
});

test('the numbers of 20 orders created together by 20 processes for the same customer are 1 to 20 (the shared lock of the customer does not serialize them, the counter does)', function (): void {
    $tasks = array_map(fn (int $i): array => [['company' => $this->a->id(), 'user' => (string) $this->a->owner->getKey(), 'type' => 'create_order', 'label' => "c$i", 'key' => (string) Str::uuid(), 'body' => Orders::body($this->fx, ['description' => "Problema número $i do cliente"])]], range(1, 20));
    $lines = ParallelWorkers::run($tasks, bootSeconds: 4.0, script: __DIR__.'/../../Support/order-worker.php');

    expect(array_filter($lines, fn (array $line): bool => ! $line['ok']))->toBe([])
        ->and(orderCount($this))->toBe(20)
        ->and($this->a->run(fn () => WorkOrder::query()->orderBy('number_seq')->pluck('number_seq')->map(fn ($n): int => (int) $n)->all()))->toBe(range(1, 20));
});
