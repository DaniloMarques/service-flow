<?php

/*
 * Child process of the concurrency tests: boots the app, waits for a shared start instant and runs creations
 * on its own database connection. Usage: php concurrency-worker.php '<json job>'.
 * Output: one JSON line per creation.
 */

use App\Modules\Tenancy\TenantContext;
use Illuminate\Contracts\Console\Kernel;
use Tests\Support\FakeWorkOrders;
use Tests\Support\IdempotencyKeyReuse;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

/** @var array{start_at: float, tasks: list<array{company: string, user: string, key: ?string, payload: string, options: array<string, mixed>}>} $job */
$job = json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR);

// Booted and connected: wait for the common start so that all processes hit the database together.
$app->make(TenantContext::class);
while (microtime(true) < $job['start_at']) {
    usleep(200);
}

foreach ($job['tasks'] as $task) {
    $startedAt = microtime(true);

    try {
        $result = FakeWorkOrders::create($task['company'], $task['user'], $task['key'], $task['payload'], $task['options']);
        $line = ['ok' => true, 'company' => $task['company']] + $result;
    } catch (IdempotencyKeyReuse $e) {
        $line = ['ok' => false, 'company' => $task['company'], 'error' => 'idempotency_key_reuse'];
    } catch (Throwable $e) {
        $line = ['ok' => false, 'company' => $task['company'], 'error' => $e::class.': '.$e->getMessage()];
    }

    $line['pid'] = getmypid();
    $line['ms'] = (int) ((microtime(true) - $startedAt) * 1000);
    echo json_encode($line), "\n";
}
