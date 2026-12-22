<?php

/*
 * Child process of the deadlock log test: two of these lock two customers in opposite orders, inside a NESTED transaction (where
 * Laravel makes a DeadlockException, a PDOException that is not a QueryException), each writing an internal note with personal data.
 * The loser reports its exception through the exception handler, as the framework does for an exception that nobody caught.
 * Usage: php deadlock-worker.php '<json job>'. Output: one JSON line per task.
 */

use App\Modules\Tenancy\TenantContext;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

/** @var array{start_at: float, tasks: list<array<string, mixed>>} $job */
$job = json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR);

while (microtime(true) < $job['start_at']) {
    usleep(200);
}

foreach ($job['tasks'] as $task) {
    config(['logging.default' => 'json', 'logging.channels.json.handler_with.stream' => $task['log']]);
    $app->make(TenantContext::class)->set($task['company'], $task['user'], 'owner');
    [$first, $second] = $task['order'];

    try {
        DB::transaction(function () use ($first, $second, $task): void {
            DB::transaction(function () use ($first, $second, $task): void {
                DB::update('update customers set internal_notes = ? where id = ?', [$task['note'], $first]);
                usleep(800_000);
                DB::update('update customers set internal_notes = ? where id = ?', [$task['note'], $second]);
            });
        });
        $line = ['ok' => true];
    } catch (Throwable $e) {
        $app->make(ExceptionHandler::class)->report($e);
        $line = ['ok' => false, 'error' => $e::class];
    }

    $app->make(TenantContext::class)->clear();
    echo json_encode($line + ['pid' => getmypid()]), "\n";
}
