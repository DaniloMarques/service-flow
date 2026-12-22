<?php

use App\Modules\Customers\Actions\CreateCustomer;
use App\Modules\Customers\Actions\CreateCustomerContact;
use App\Modules\Customers\Models\Customer;
use App\Modules\Customers\Models\CustomerAsset;
use App\Modules\Customers\Models\CustomerContact;
use Tests\Support\Cleanup;
use Tests\Support\ParallelWorkers;
use Tests\Support\ResetValkey;
use Tests\Support\Tenants;

// US-CUS-05, US-CUS-07 and US-CUS-02 under concurrency: real PHP processes, each with its own database connection, make the same
// change at the same instant. The customer row is locked and the unique indexes stand behind it, so the rule holds in the
// committed data: one primary contact, one equipment per serial number, one customer per document.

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

function customerTask(object $test, array $task): array
{
    return ['company' => $test->a->id(), 'user' => (string) $test->a->owner->getKey(), 'customer' => $test->customer, ...$task];
}

function runCustomerWorkers(array $tasksPerProcess): array
{
    return ParallelWorkers::run($tasksPerProcess, script: __DIR__.'/../../Support/customer-worker.php');
}

test('six contacts that each ask to be the primary one, at the same instant: all are created and exactly one is the primary', function (): void {
    $lines = runCustomerWorkers(array_map(fn (int $n): array => [customerTask($this, ['type' => 'contact', 'name' => "pessoa$n", 'is_primary' => true])], range(1, 6)));

    expect($lines)->toHaveCount(6)->and(array_column($lines, 'ok'))->each->toBeTrue()
        ->and(count(array_unique(array_column($lines, 'pid'))))->toBe(6);
    $this->a->run(function (): void {
        expect(CustomerContact::query()->where('customer_id', $this->customer)->count())->toBe(6)
            ->and(CustomerContact::query()->where('customer_id', $this->customer)->where('is_primary', true)->count())->toBe(1);
    });
});

test('four contacts moved to the primary place at the same instant: one primary remains', function (): void {
    $ids = $this->a->run(function (): array {
        $first = app(CreateCustomerContact::class)->handle($this->customer, ['name' => 'primeira', 'email' => 'p@example.test']);
        $others = array_map(fn (int $n): string => (string) app(CreateCustomerContact::class)->handle($this->customer, ['name' => "outra$n", 'email' => "o$n@example.test"])->getKey(), range(1, 4));

        return [(string) $first->getKey(), ...$others];
    });

    $lines = runCustomerWorkers(array_map(fn (string $id): array => [customerTask($this, ['type' => 'move_primary', 'contact' => $id])], array_slice($ids, 1)));

    expect(array_column($lines, 'ok'))->each->toBeTrue();
    $this->a->run(function (): void {
        expect(CustomerContact::query()->where('customer_id', $this->customer)->where('is_primary', true)->count())->toBe(1);
    });
});

test('six requests for the same serial number of the same customer: one equipment, five 409', function (): void {
    $lines = runCustomerWorkers(array_fill(0, 6, [customerTask($this, ['type' => 'asset', 'serial' => 'SN-CORRIDA'])]));

    $ok = array_filter($lines, fn (array $line): bool => $line['ok']);
    expect($lines)->toHaveCount(6)->and($ok)->toHaveCount(1)
        ->and(array_unique(array_column(array_filter($lines, fn (array $line): bool => ! $line['ok']), 'error')))->toBe(['asset_serial_duplicate']);
    $this->a->run(fn () => expect(CustomerAsset::query()->where('customer_id', $this->customer)->count())->toBe(1));
});

test('six registrations of the same CPF at the same instant: one customer, five 409 customer_document_duplicate, no 500', function (): void {
    $lines = runCustomerWorkers(array_map(fn (int $n): array => [customerTask($this, ['type' => 'customer', 'name' => "Pessoa $n", 'document' => '529.982.247-25'])], range(1, 6)));

    $ok = array_filter($lines, fn (array $line): bool => $line['ok']);
    expect($lines)->toHaveCount(6)->and($ok)->toHaveCount(1)
        ->and(array_unique(array_column(array_filter($lines, fn (array $line): bool => ! $line['ok']), 'error')))->toBe(['customer_document_duplicate']);
    $this->a->run(fn () => expect(Customer::query()->whereNotNull('document_hash')->count())->toBe(1));
});
