<?php

/*
 * Child process of the concurrent tests of the orders: boots the app, waits for a shared start instant, enters the tenant of the task as
 * its owner and runs ONE production action on its own database connection. Usage: php order-worker.php '<json job>'. Output: one JSON line per task.
 *
 * It also runs the actions of the workflow of the orders and the ones that deactivate a technician or change a role, so the races between them are real.
 *
 * A test widens the window of a race without touching the production code: `hold` names a lock statement (a table and `for share` or
 * `for update`) after which this process sleeps for `hold_ms` (after `skip` earlier ones, when there are some) while it still holds the lock, by a listener on the queries of the process. The
 * other process starts `delay_ms` later, so it meets the lock; without the lock in the production code it would not wait, and the test fails.
 */

use App\Modules\Catalog\Actions\ArchiveService;
use App\Modules\Customers\Actions\ArchiveCustomer;
use App\Modules\Customers\Actions\DeleteCustomerContact;
use App\Modules\Identity\Actions\ChangeUserRole;
use App\Modules\Identity\Actions\DeactivateUser;
use App\Modules\Identity\Models\User;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Workforce\Actions\DeactivateTechnician;
use App\Modules\WorkOrders\Actions\CreateWorkOrder;
use App\Modules\WorkOrders\Actions\ReassignWorkOrder;
use App\Modules\WorkOrders\Actions\RescheduleWorkOrder;
use App\Modules\WorkOrders\Actions\TransitionWorkOrder;
use App\Modules\WorkOrders\Actions\UpdateWorkOrder;
use App\Support\Http\ProblemException;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

/** @var array{start_at: float, tasks: list<array<string, mixed>>} $job */
$job = json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR);

$hold = null;
DB::listen(function (QueryExecuted $query) use (&$hold): void {
    if ($hold !== null && str_contains($query->sql, $hold['table']) && str_contains($query->sql, $hold['lock'])) {
        // `skip` lock statements go by before the sleep (an edition that locks two customers holds after the second)
        if (($hold['skip'] ?? 0) > 0) {
            $hold['skip']--;

            return;
        }
        usleep($hold['hold_ms'] * 1000);
        $hold = null;
    }
});

while (microtime(true) < $job['start_at']) {
    usleep(200);
}

foreach ($job['tasks'] as $task) {
    $app->make(TenantContext::class)->set($task['company'], $task['user'], 'owner');
    usleep((int) (($task['delay_ms'] ?? 0) * 1000));
    $hold = isset($task['hold']) ? $task['hold'] : null;
    $startedAt = microtime(true);

    try {
        $actor = User::query()->findOrFail($task['user']);
        match ($task['type']) {
            'create_order' => $app->make(CreateWorkOrder::class)->handle($actor, $task['body'], (string) ($task['key'] ?? (string) Str::uuid())),
            'update_order' => $app->make(UpdateWorkOrder::class)->handle($actor, $task['order'], $task['body']),
            'archive_customer' => $app->make(ArchiveCustomer::class)->handle($task['customer']),
            'delete_contact' => $app->make(DeleteCustomerContact::class)->handle($task['customer'], $task['contact'], null),
            'archive_service' => $app->make(ArchiveService::class)->handle($task['service']),
            // the workflow: the production actions, as the user of the task
            'transition' => $app->make(TransitionWorkOrder::class)->handle($actor, $task['order'], $task['action'], $task['body']),
            'reassign' => $app->make(ReassignWorkOrder::class)->handle($actor, $task['order'], $task['body']),
            'reschedule' => $app->make(RescheduleWorkOrder::class)->handle($actor, $task['order'], $task['body']),
            'deactivate_user' => $app->make(DeactivateUser::class)->handle($actor, $task['user_to_change']),
            'deactivate_technician' => $app->make(DeactivateTechnician::class)->handle($actor, $task['technician']),
            'change_role' => $app->make(ChangeUserRole::class)->handle($actor, $task['user_to_change'], $task['role']),
        };
        $line = ['ok' => true];
    } catch (ProblemException $e) {
        $line = ['ok' => false, 'error' => $e->problemCode];
    } catch (ValidationException $e) {
        $line = ['ok' => false, 'error' => 'validation_failed', 'fields' => array_map(fn (array $messages): string => (string) $messages[0], $e->errors())];
    } catch (Throwable $e) {
        $line = ['ok' => false, 'error' => $e::class.': '.$e->getMessage(), 'sqlstate' => $e->getPrevious()?->getCode()];
    }

    $app->make(TenantContext::class)->clear();
    $hold = null;
    echo json_encode($line + ['pid' => getmypid(), 'type' => $task['type'], 'label' => $task['label'] ?? $task['type'], 'started_at' => $startedAt, 'finished_at' => microtime(true)]), "\n";
}
