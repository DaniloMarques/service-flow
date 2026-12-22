<?php

/*
 * Child process of the concurrent acceptance tests: boots the app, waits for a shared start instant and accepts an invitation
 * through the production action, with a request that has an in memory session, on its own database connection.
 * Usage: php accept-invitation-worker.php '<json job>'. Output: one JSON line per task.
 */

use App\Modules\Identity\Actions\AcceptInvitation;
use App\Support\Http\ProblemException;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Session\ArraySessionHandler;
use Illuminate\Session\Store;
use Illuminate\Validation\ValidationException;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

/** @var array{start_at: float, tasks: list<array{token: string, name: ?string, password: string}>} $job */
$job = json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR);

$action = $app->make(AcceptInvitation::class);
while (microtime(true) < $job['start_at']) {
    usleep(200);
}

foreach ($job['tasks'] as $task) {
    usleep((int) (($task['delay_ms'] ?? 0) * 1000));
    $request = Request::create('/api/v1/invitations/token/accept', 'POST', server: ['REMOTE_ADDR' => '203.0.113.50']);
    $request->setLaravelSession(new Store('test', new ArraySessionHandler(120)));

    try {
        $user = $action->handle($request, $task['token'], $task['name'], $task['password']);
        $line = ['ok' => true, 'user_id' => (string) $user->getKey()];
    } catch (ProblemException $e) {
        $line = ['ok' => false, 'error' => $e->problemCode];
    } catch (ValidationException $e) {
        $line = ['ok' => false, 'error' => 'validation_failed', 'fields' => array_keys($e->errors())];
    } catch (Throwable $e) {
        $line = ['ok' => false, 'error' => $e::class.': '.$e->getMessage()];
    }

    $line['pid'] = getmypid();
    echo json_encode($line), "\n";
}
