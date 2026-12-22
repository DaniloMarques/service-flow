<?php

/*
 * Child process of the concurrent customer tests: boots the app, waits for a shared start instant, enters the tenant of the task
 * and runs a production action on its own database connection.
 * Usage: php customer-worker.php '<json job>'. Output: one JSON line per task.
 */

use App\Modules\Customers\Actions\ArchiveCustomer;
use App\Modules\Customers\Actions\CreateCustomer;
use App\Modules\Customers\Actions\CreateCustomerAsset;
use App\Modules\Customers\Actions\CreateCustomerContact;
use App\Modules\Customers\Actions\UpdateCustomerContact;
use App\Modules\Customers\Queries\CustomerLookup;
use App\Modules\Tenancy\TenantContext;
use App\Support\Http\ProblemException;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

/** @var array{start_at: float, tasks: list<array<string, mixed>>} $job */
$job = json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR);

while (microtime(true) < $job['start_at']) {
    usleep(200);
}

foreach ($job['tasks'] as $task) {
    $app->make(TenantContext::class)->set($task['company'], $task['user'], 'owner');
    usleep((int) (($task['delay_ms'] ?? 0) * 1000));
    $startedAt = microtime(true);

    try {
        $line = match ($task['type']) {
            'contact' => ['ok' => true, 'id' => (string) $app->make(CreateCustomerContact::class)->handle($task['customer'], ['name' => $task['name'], 'email' => $task['name'].'@example.test', 'is_primary' => $task['is_primary']])->getKey()],
            'move_primary' => ['ok' => true, 'id' => (string) $app->make(UpdateCustomerContact::class)->handle($task['customer'], $task['contact'], ['is_primary' => true])->getKey()],
            'asset' => ['ok' => true, 'id' => (string) $app->make(CreateCustomerAsset::class)->handle($task['customer'], ['asset_type' => 'Split', 'serial_number' => $task['serial']])->getKey()],
            // what a change of a part of the customer does: lock the active customer, keep the lock for a while, commit. (The creation of an
            // order, which locks it in shared mode, has its races in OrderRaceTest, with real orders.)
            'hold_lock' => (function () use ($app, $task): array {
                DB::transaction(function () use ($app, $task): void {
                    $app->make(CustomerLookup::class)->lockActive($task['customer']);
                    usleep((int) ($task['hold_ms'] * 1000));
                });

                return ['ok' => true, 'committed_at' => microtime(true)];
            })(),
            'archive' => (function () use ($app, $task): array {
                $app->make(ArchiveCustomer::class)->handle($task['customer']);

                return ['ok' => true];
            })(),
            'customer' => ['ok' => true, 'id' => $app->make(CreateCustomer::class)->handle(['type' => 'individual', 'name' => $task['name'], 'email' => 'c@example.test', 'document' => $task['document']], null)->body['data']['id']],
        };
    } catch (ProblemException $e) {
        $line = ['ok' => false, 'error' => $e->problemCode];
    } catch (ValidationException $e) {
        $line = ['ok' => false, 'error' => 'validation_failed', 'fields' => array_keys($e->errors())];
    } catch (Throwable $e) {
        $line = ['ok' => false, 'error' => $e::class];
    }

    $app->make(TenantContext::class)->clear();
    $line['pid'] = getmypid();
    $line['started_at'] = $startedAt;
    $line['finished_at'] = microtime(true);
    echo json_encode($line), "\n";
}
