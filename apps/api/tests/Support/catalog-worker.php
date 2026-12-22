<?php

/*
 * Child process of the concurrent catalog and technician tests: boots the app, waits for a shared start instant, enters the tenant of
 * the task and runs a production action on its own database connection.
 * Usage: php catalog-worker.php '<json job>'. Output: one JSON line per task.
 */

use App\Modules\Catalog\Actions\ArchiveServiceCategory;
use App\Modules\Catalog\Actions\CreateService;
use App\Modules\Catalog\Actions\CreateServiceCategory;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Workforce\Actions\CreateTechnician;
use App\Support\Http\ProblemException;
use Illuminate\Contracts\Console\Kernel;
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

    try {
        $line = match ($task['type']) {
            'category' => ['ok' => true, 'id' => (string) $app->make(CreateServiceCategory::class)->handle(['name' => $task['name']])->getKey()],
            'service' => ['ok' => true, 'id' => (string) $app->make(CreateService::class)->handle(['category_id' => $task['category'], 'name' => $task['name']])->getKey()],
            'archive_category' => (function () use ($app, $task): array {
                $app->make(ArchiveServiceCategory::class)->handle($task['category']);

                return ['ok' => true];
            })(),
            'technician' => ['ok' => true, 'id' => (string) $app->make(CreateTechnician::class)->handle(['user_id' => $task['technician_user']])->getKey()],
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
    echo json_encode($line), "\n";
}
