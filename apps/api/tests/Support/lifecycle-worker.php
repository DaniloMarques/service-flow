<?php

/*
 * Child process of the lock order test: boots the app, waits for a shared start instant, enters the tenant of the task as its
 * owner and runs ONE production action that changes a member and his technician profile, on its own database connection.
 * Usage: php lifecycle-worker.php '<json job>'. Output: one JSON line per task.
 */

use App\Modules\Identity\Actions\AcceptInvitation;
use App\Modules\Identity\Actions\ChangeUserRole;
use App\Modules\Identity\Actions\DeactivateUser;
use App\Modules\Identity\Actions\ReactivateUser;
use App\Modules\Identity\Contracts\TechnicianLifecycle;
use App\Modules\Identity\Models\CompanyUser;
use App\Modules\Identity\Models\User;
use App\Modules\Tenancy\Actions\NextCounterValue;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Workforce\Actions\ArchiveTechnician;
use App\Modules\Workforce\Actions\DeactivateTechnician;
use App\Modules\Workforce\Actions\ReactivateTechnician;
use App\Modules\Workforce\Models\Technician;
use App\Modules\WorkOrders\Models\WorkOrder;
use App\Support\Http\ProblemException;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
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
    $app->make(TenantContext::class)->set($task['company'], $task['actor'], 'owner');
    $actor = User::query()->findOrFail($task['actor']);
    usleep((int) (($task['delay_ms'] ?? 0) * 1000));
    try {
        match ($task['type']) {
            // A transaction that holds a lock for a while and then commits what an action of its own would have done:
            // it widens, in a way that does not depend on the speed of the machine, the window that a missing lock leaves open
            'hold_link' => DB::transaction(function () use ($task, $app): void {
                CompanyUser::query()->where('user_id', $task['user'])->lockForUpdate()->first();
                usleep((int) ($task['hold_ms'] * 1000));
                CompanyUser::query()->where('user_id', $task['user'])->update(['status' => 'active', 'deactivated_at' => null, 'deactivated_by' => null, 'role_key' => 'technician']);
                $app->make(TechnicianLifecycle::class)->reactivateProfile($task['user']);
            }),
            'accept' => (function () use ($app, $task): void {
                $request = Request::create('/api/v1/invitations/token/accept', 'POST', server: ['REMOTE_ADDR' => '203.0.113.50']);
                $request->setLaravelSession(new Store('test', new ArraySessionHandler(120)));
                $app->make(AcceptInvitation::class)->handle($request, $task['token'], null, 'password');
            })(),
            // The lock of the profile, kept for a while, and then what an assignment of an order to the technician commits (the order is written as the
            // workflow leaves it, `assigned`, with the technician, so this holder commits at an instant the test chooses; the races with the real action
            // of the assignment are in `WorkflowRaceTest`): a REAL order, read by the real guard
            'hold_profile' => DB::transaction(function () use ($task, $app): void {
                Technician::query()->where('user_id', $task['user'])->lockForUpdate()->first();
                usleep((int) ($task['hold_ms'] * 1000));
                $order = new WorkOrder([
                    'number_seq' => $app->make(NextCounterValue::class)(), 'number_year' => (int) now()->format('Y'), 'customer_id' => $task['order']['customer'],
                    'address_id' => $task['order']['address'], 'service_id' => $task['order']['service'], 'priority' => 'normal',
                    'description' => 'Ordem atribuída durante a corrida.', 'estimated_duration_minutes' => 60, 'created_by' => $task['actor'],
                ]);
                $order->forceFill(['status' => 'assigned', 'technician_id' => $task['technician']])->save();
            }),
            'deactivate_user' => $app->make(DeactivateUser::class)->handle($actor, $task['user']),
            'reactivate_user' => $app->make(ReactivateUser::class)->handle($actor, $task['user']),
            'change_role' => $app->make(ChangeUserRole::class)->handle($actor, $task['user'], $task['role']),
            'deactivate_technician' => $app->make(DeactivateTechnician::class)->handle($actor, $task['technician']),
            'reactivate_technician' => $app->make(ReactivateTechnician::class)->handle($actor, $task['technician']),
            'archive_technician' => $app->make(ArchiveTechnician::class)->handle($actor, $task['technician']),
        };
        $line = ['ok' => true];
    } catch (ProblemException $e) {
        $line = ['ok' => false, 'error' => $e->problemCode];
    } catch (Throwable $e) {
        $line = ['ok' => false, 'error' => $e::class, 'sqlstate' => $e instanceof PDOException ? $e->getCode() : ($e->getPrevious()?->getCode())];
    }

    $app->make(TenantContext::class)->clear();
    $line += ['pid' => getmypid(), 'type' => $task['type'], 'pair' => $task['pair']];
    echo json_encode($line), "\n";
}
