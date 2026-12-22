<?php

use App\Modules\Customers\Actions\CreateCustomer;
use App\Modules\Customers\Models\Customer;
use Tests\Support\Cleanup;
use Tests\Support\ParallelWorkers;
use Tests\Support\ResetValkey;
use Tests\Support\Tenants;

// The promise: archiving a customer takes the row lock, so an operation that holds the same lock (a change of
// a contact, an address, a piece of equipment) and the archive run one after the other, never together. With real processes: one
// keeps the lock of the active customer for 2 seconds, the other asks to archive half a second later. The archive has to wait for the
// first to commit; an archive without the lock would finish at once, while the first is still holding. The same race with the REAL
// creation of an order (the lock in shared mode, the order counted by the archive) is in OrderRaceTest.

beforeEach(function (): void {
    ResetValkey::all();
    Cleanup::all();
    $this->a = Tenants::create('Empresa A');
    $this->customer = $this->a->run(fn () => app(CreateCustomer::class)->handle(['type' => 'company', 'name' => 'Condomínio Aurora', 'email' => 'a@example.test'], null)->body['data']['id']);
});

afterEach(function (): void {
    ResetValkey::all();
    Cleanup::all();
});

test('the archive of a customer waits for the lock held by another transaction, and is refused afterwards only if the customer was archived by it', function (): void {
    $task = fn (array $extra): array => [['company' => $this->a->id(), 'user' => (string) $this->a->owner->getKey(), 'customer' => $this->customer, ...$extra]];

    $lines = ParallelWorkers::run([
        $task(['type' => 'hold_lock', 'hold_ms' => 2000]),
        $task(['type' => 'archive', 'delay_ms' => 500]),
    ], bootSeconds: 5.0, script: __DIR__.'/../../Support/customer-worker.php');

    $holder = collect($lines)->firstWhere('committed_at');
    $archive = collect($lines)->first(fn (array $line): bool => ! isset($line['committed_at']));
    expect($holder['ok'])->toBeTrue()->and($archive['ok'])->toBeTrue()
        // the archive did not finish before the holder committed: it was waiting for the lock
        ->and($archive['finished_at'])->toBeGreaterThanOrEqual($holder['committed_at'] - 0.01)
        ->and($archive['finished_at'] - $archive['started_at'])->toBeGreaterThan(1.0);
    $this->a->run(fn () => expect(Customer::withTrashed()->findOrFail($this->customer)->trashed())->toBeTrue());
});

test('a change that arrives after the archive finds the customer archived: the lock of the active customer is refused with a 409', function (): void {
    $task = fn (array $extra): array => [['company' => $this->a->id(), 'user' => (string) $this->a->owner->getKey(), 'customer' => $this->customer, ...$extra]];

    $lines = ParallelWorkers::run([
        $task(['type' => 'archive']),
        $task(['type' => 'hold_lock', 'hold_ms' => 100, 'delay_ms' => 1500]),
    ], bootSeconds: 5.0, script: __DIR__.'/../../Support/customer-worker.php');

    $holder = collect($lines)->first(fn (array $line): bool => ! $line['ok']);
    expect($holder['error'] ?? null)->toBe('customer_archived');
});
