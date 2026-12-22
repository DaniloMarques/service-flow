<?php

use App\Modules\Customers\Models\Customer;
use Illuminate\Database\DeadlockException;
use Tests\Support\Cleanup;
use Tests\Support\ParallelWorkers;
use Tests\Support\ResetValkey;
use Tests\Support\Tenants;

// NFR-OBS-01: inside a nested transaction Laravel makes a `DeadlockException` of a deadlock, which is a PDOException and not a
// QueryException, and keeps the QueryException (with the values) as `previous`. Two real processes lock two customers in opposite
// orders and write an internal note with a phone and an e-mail; the loser is reported by the exception handler. The log has the class,
// the SQLSTATE and the SQL with `?`, and none of the values.

beforeEach(function (): void {
    ResetValkey::all();
    Cleanup::all();
    $this->a = Tenants::create('Empresa A');
});

afterEach(function (): void {
    ResetValkey::all();
    Cleanup::all();
});

test('a real deadlock in a nested transaction is logged without the note, the phone and the e-mail', function (): void {
    $customers = $this->a->run(fn () => [
        (string) Customer::query()->create(['type' => 'company', 'name' => 'Cliente Um', 'email' => 'um@example.test', 'created_by' => $this->a->owner->getKey()])->getKey(),
        (string) Customer::query()->create(['type' => 'company', 'name' => 'Cliente Dois', 'email' => 'dois@example.test', 'created_by' => $this->a->owner->getKey()])->getKey(),
    ]);
    $stream = tempnam(sys_get_temp_dir(), 'sf-deadlock-log-');
    $note = 'Ligar para (11) 98888-7777 ou escrever para dono.secreto@example.test';
    $task = fn (array $order): array => [['company' => $this->a->id(), 'user' => (string) $this->a->owner->getKey(), 'order' => $order, 'note' => $note, 'log' => $stream]];

    $lines = ParallelWorkers::run([$task($customers), $task(array_reverse($customers))], bootSeconds: 5.0, script: __DIR__.'/../../Support/deadlock-worker.php');
    $log = (string) file_get_contents($stream);
    @unlink($stream);

    $victims = array_values(array_filter($lines, fn (array $line): bool => ! $line['ok']));
    expect($victims)->toHaveCount(1)->and($victims[0]['error'])->toBe(DeadlockException::class);
    // the test is not vacuous: the failure is in the log, with its class, the SQLSTATE of a deadlock and the SQL with its placeholders
    expect($log)->toContain('40P01')->toContain('DeadlockException')->toContain('update customers set internal_notes = ?');
    foreach (['dono.secreto@example.test', '98888-7777', 'Ligar para', 'DETAIL', 'Process '] as $value) {
        expect($log)->not->toContain($value, "the log holds `$value`");
    }
});
