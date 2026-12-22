<?php

/*
 * Child process of the concurrency tests: boots the app, waits for a shared start instant and runs creations of REAL orders on its own
 * database connection, through the production action `CreateWorkOrder` (the idempotency key, the references, the numbering and the table
 * `work_orders` are the ones that ship). Usage: php concurrency-worker.php '<json job>'. Output: one JSON line per creation.
 *
 * What a test needs to widen or to break is done from outside the production code, with a listener on the queries of the process: `hold_ms`
 * keeps the transaction (and so the lock of the counter) for a while right after the counter was taken, and `fail_after_key` fails the
 * request right after the idempotency key was written. `naive` is the control: the rejected MAX()+1 numbering, written here and never in the application.
 */

use App\Modules\Identity\Models\User;
use App\Modules\Tenancy\TenantContext;
use App\Modules\WorkOrders\Actions\CreateWorkOrder;
use App\Modules\WorkOrders\Models\WorkOrder;
use App\Support\Http\ProblemException;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

/** @var array{start_at: float, tasks: list<array{company: string, user: string, key: ?string, body: array<string, mixed>, options: array<string, mixed>}>} $job */
$job = json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR);

/** What the listener has to do for the task that is running now. */
$state = ['hold_ms' => 0, 'fail_after_key' => false, 'counter_ms' => 0];
DB::listen(function (QueryExecuted $query) use (&$state): void {
    if (str_contains($query->sql, 'company_counters')) {
        $state['counter_ms'] = (int) $query->time;
        if ($state['hold_ms'] > 0) {
            usleep($state['hold_ms'] * 1000);
        }
    }
    if ($state['fail_after_key'] && str_contains($query->sql, 'insert into idempotency_keys')) {
        throw new RuntimeException('failure after the idempotency key was inserted');
    }
});

// Booted and connected: wait for the common start so that all processes hit the database together.
$app->make(TenantContext::class);
while (microtime(true) < $job['start_at']) {
    usleep(200);
}

foreach ($job['tasks'] as $task) {
    $startedAt = microtime(true);
    $state = ['hold_ms' => $task['options']['hold_ms'] ?? 0, 'fail_after_key' => $task['options']['fail_after_key'] ?? false, 'counter_ms' => 0] + $state;

    try {
        $line = $app->make(TenantContext::class)->run($task['company'], function () use ($app, $task, &$state): array {
            $backend = (int) DB::selectOne('select pg_backend_pid() as pid')->pid;

            if ($task['options']['naive'] ?? false) {
                // the numbering that was rejected: the maximum read before anyone commits
                $order = DB::transaction(function () use ($task): WorkOrder {
                    $seq = (int) DB::selectOne('select coalesce(max(number_seq), 0) + 1 as n from work_orders')->n;
                    DB::select('select pg_sleep(?)', [($task['options']['hold_ms'] ?? 0) / 1000]);
                    $order = new WorkOrder([...array_intersect_key($task['body'], array_flip(['customer_id', 'address_id', 'service_id', 'description'])), 'number_seq' => $seq, 'number_year' => 2026, 'estimated_duration_minutes' => 60, 'created_by' => $task['user']]);
                    $order->save();

                    return $order;
                });

                return ['replayed' => false, 'status' => 201, 'body' => ['data' => ['id' => $order->getKey(), 'number_seq' => $order->number_seq]], 'wait_ms' => 0, 'backend_pid' => $backend];
            }

            $actor = User::query()->findOrFail($task['user']);
            $outcome = $app->make(CreateWorkOrder::class)->handle($actor, $task['body'], (string) $task['key']);

            return ['replayed' => $outcome->replayed, 'status' => $outcome->status, 'body' => $outcome->body, 'wait_ms' => $state['counter_ms'], 'backend_pid' => $backend];
        }, $task['user'], 'owner');
        $line = ['ok' => true, 'company' => $task['company']] + $line;
    } catch (ProblemException $e) {
        $line = ['ok' => false, 'company' => $task['company'], 'error' => $e->problemCode];
    } catch (Throwable $e) {
        $line = ['ok' => false, 'company' => $task['company'], 'error' => $e::class.': '.$e->getMessage()];
    }

    $line['pid'] = getmypid();
    $line['ms'] = (int) ((microtime(true) - $startedAt) * 1000);
    echo json_encode($line), "\n";
}
