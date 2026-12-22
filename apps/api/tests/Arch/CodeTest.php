<?php

use App\Modules\Files\FilesServiceProvider;
use App\Modules\Identity\Jobs\SendPasswordResetMail;
use App\Modules\Identity\Rbac\PermissionMatrix;
use App\Modules\Tenancy\Concerns\BelongsToTenant;
use App\Modules\Tenancy\Jobs\TenantAwareJob;
use App\Support\Queue\HeartbeatJob;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Symfony\Component\Finder\Finder;
use Tests\Support\OpenApiContract;

// ARQ-04, ARQ-05 (scope escapes, raw SQL, named connections), ARQ-07, ARQ-08, ARQ-09 and the module dependency rules of ADR-0014, over the source code.

arch('no debugging leftovers')
    ->expect(['dd', 'dump', 'var_dump', 'ray'])
    ->not->toBeUsed();

/** @return list<class-string> */
function classesIn(string $directory): array
{
    $classes = [];
    foreach ((new Finder)->files()->in(app_path($directory))->name('*.php') as $file) {
        $classes[] = 'App\\'.str_replace(['/', '.php'], ['\\', ''], str_replace(app_path().'/', '', $file->getPathname()));
    }

    return $classes;
}

test('ARQ-04: every model of a tenant table uses BelongsToTenant, none is unguarded, company_id is never fillable', function (): void {
    $globalModels = ['User', 'Permission', 'Company', 'RememberToken'];
    $models = array_filter(classesIn('Modules'), fn (string $class): bool => is_subclass_of($class, Model::class));

    expect($models)->not->toBeEmpty();

    foreach ($models as $class) {
        $model = new $class;
        $hasCompanyId = DB::selectOne("select count(*) c from pg_attribute where attrelid = ?::regclass and attname = 'company_id' and not attisdropped", [$model->getTable()])->c > 0;

        if ($hasCompanyId) {
            expect(class_uses_recursive($class))->toHaveKey(BelongsToTenant::class);
        } else {
            expect($globalModels)->toContain(class_basename($class));
        }

        expect($model->getGuarded())->not->toBe([], "$class must not use \$guarded = []")
            ->and($model->getFillable())->not->toContain('company_id');
    }
});

test('lazy loading throws outside production, and phpunit.xml runs the tests in random order', function (): void {
    expect(Model::preventsLazyLoading())->toBeTrue()
        ->and(file_get_contents(base_path('phpunit.xml')))->toContain('executionOrder="random"');
});

test('ARQ-05: scope escapes and raw SQL appear only in the listed classes', function (): void {
    $patterns = '/withoutGlobalScopes?\(|DB::(table|select|selectOne|insert|update|delete|statement|unprepared|connection)\(|\bUser::query\(/';

    // file => why it may use them
    $allowed = [
        'Support/Database/Rls.php' => 'migration helper (DDL as sf_owner)',
        'Support/Health/ReadinessChecker.php' => 'select 1, no tenant data',
        'Modules/Tenancy/Actions/NextCounterValue.php' => 'the atomic counter statement (data-model.md 5.1)',
        'Modules/Tenancy/Idempotency/RunIdempotently.php' => 'the idempotency key statements of data-model.md 5.2 (ON CONFLICT DO NOTHING, replay read)',
        'Modules/Tenancy/Console/PruneIdempotencyKeys.php' => 'calls the maintenance function that sweeps expired keys of every company',
        'Modules/Identity/Invitations/InvitationLookup.php' => 'calls auth_find_invitation (SECURITY DEFINER): the public acceptance finds the invitation by token hash without a tenant',
        'Modules/Identity/Console/PruneInvitations.php' => 'calls the maintenance function that sweeps old invitations of every company',
        'Modules/Identity/Actions/GetOnboardingProgress.php' => 'asks whether the services and customers tables have a row, under row level security (Identity does not depend on Catalog or Customers)',
        'Modules/Identity/Rbac/PermissionCatalog.php' => 'global permission catalog upsert, on the connection of the migration (sf_owner); the only place that names a connection',
        'Modules/Identity/Models/CompanyUser.php' => 'ofAccount(): login lists the links of one account (policy user_id branch)',
        'Modules/Identity/Actions/RegisterCompany.php' => 'User::query() creates the owner account (users is global)',
        'Modules/Identity/Actions/SignUpCompany.php' => 'User::query() reads the owner just created (users is global)',
        'Modules/Identity/Auth/AccountDirectory.php' => 'the one reader of accounts before a tenant exists: by e-mail, login and reset (users is global)',
        'Modules/Identity/Http/Middleware/RestoreRememberedSession.php' => 'User::query() loads the account of a valid device token (users is global)',
        'Modules/Identity/Jobs/SendPasswordResetMail.php' => 'no tenant job: reads the account by id (users is global)',
        'Modules/WorkOrders/Queries/WorkOrderTimeline.php' => 'the timeline is a UNION of two tables (status history and audit log) read as one list, scoped by company and order in both branches, under row level security',
        'Modules/WorkOrders/Console/CleanupAttachments.php' => 'calls attachment_cleanup_companies (SECURITY DEFINER, ids only) to learn which companies have attachments to clean; the cleaning is a job per company, inside its tenant',
        'Modules/Files/Poc/PocAttachmentRepository.php' => 'proof only: the test table behind the repository port; replaced by the model of work_order_attachments',
    ];

    $found = [];
    foreach ((new Finder)->files()->in(app_path())->name('*.php') as $file) {
        $path = str_replace(app_path().'/', '', $file->getPathname());
        if (preg_match($patterns, $file->getContents()) === 1) {
            $found[] = $path;
        }
    }

    sort($found);
    $expected = array_keys($allowed);
    sort($expected);

    expect($found)->toBe($expected);
});

test('ARQ-07: every queued class extends TenantAwareJob, or sits in the closed list of tenant-free jobs', function (): void {
    // Closed list (multi-tenancy.md 5.2): the global account jobs (password reset mail) and the liveness job.
    // Neither reads a tenant table; each one has a test that proves it runs with an empty database context.
    $tenantFree = [SendPasswordResetMail::class, HeartbeatJob::class];

    foreach (classesIn('') as $class) {
        if (class_exists($class) && is_a($class, ShouldQueue::class, true) && $class !== TenantAwareJob::class) {
            expect(is_subclass_of($class, TenantAwareJob::class) || in_array($class, $tenantFree, true))->toBeTrue("$class");
        }
    }

    expect(class_exists(TenantAwareJob::class))->toBeTrue();
});

test('ARQ-07: the queue connection dispatches after the commit, so no job runs before its data exists', function (): void {
    expect(config('queue.connections.redis.after_commit'))->toBeTrue()
        ->and(config('queue.default'))->toBe('redis');
});

test('ARQ-08: every route is public by the contract, signed in by the contract, or has auth, tenant and permission middleware', function (): void {
    // Outside the contract: health checks and the framework liveness route (async-cache-files.md 6.4).
    $public = ['api/health/live', 'api/health/ready', 'up'];
    $signedInOnly = [];

    // Inside the contract: x-required-permission "public" is the closed list of BR-PER-01; "none (autenticado)" is
    // "apenas usuario autenticado" (still auth + tenant + limit); anything else needs a permission middleware.
    foreach (OpenApiContract::operations() as $operation) {
        if ($operation['permission'] === 'public') {
            $public[] = $operation['uri'];
        } elseif (str_starts_with($operation['permission'], 'none')) {
            $signedInOnly[] = $operation['uri'];
        }
    }

    $unprotected = [];

    foreach (Route::getRoutes() as $route) {
        if (in_array($route->uri(), $public, true)) {
            continue;
        }

        $middleware = collect($route->gatherMiddleware())->map(fn ($m) => is_string($m) ? $m : 'closure');
        $hasPermission = $middleware->contains(fn (string $m): bool => str_starts_with($m, 'permission:') || str_starts_with($m, 'permission-any:'));
        $hasSignedIn = $middleware->contains('auth') && $middleware->contains('tenant');
        $exemptFromPermission = in_array($route->uri(), $signedInOnly, true) && $middleware->contains('limit:api-authenticated');

        if (! ($hasSignedIn && ($hasPermission || $exemptFromPermission))) {
            $unprotected[] = $route->uri();
        }
    }

    expect($unprotected)->toBe([]);
});

test('ARQ-08: no route serves the local disk (the old storage/{path} route is gone)', function (): void {
    $uris = collect(Route::getRoutes()->getRoutes())->map->uri()->all();

    expect(array_filter($uris, fn (string $uri): bool => str_starts_with($uri, 'storage/')))->toBe([])
        ->and(config('filesystems.disks.local.serve'))->toBeFalse();
});

test('ARQ-10 (part): the proof routes of the delivery exist only with the flag on, outside production, and nowhere else in the code', function (): void {
    // Off in the test environment (and by default): no route, and the pure rule of the provider
    expect(array_filter(array_keys(Route::getRoutes()->getRoutesByName()), fn (string $name): bool => str_starts_with($name, 'poc.')))->toBe([])
        ->and(config('serviceflow.files.poc_routes'))->toBeFalse()
        ->and(FilesServiceProvider::pocAllowed(false, 'local'))->toBeFalse()
        ->and(FilesServiceProvider::pocAllowed(true, 'local'))->toBeTrue()
        ->and(FilesServiceProvider::pocAllowed(true, 'testing'))->toBeTrue()
        ->and(FilesServiceProvider::pocAllowed(true, 'production'))->toBeFalse()
        ->and(file_get_contents(config_path('serviceflow.php')))->toContain("env('FILES_POC_ROUTES', false)");

    // Nothing but the provider and the proof files may mention the proof classes
    $mentions = [];
    foreach ((new Finder)->files()->in([app_path(), base_path('routes'), base_path('bootstrap')])->name('*.php') as $file) {
        $path = str_replace(base_path().'/', '', $file->getPathname());
        if (str_contains($file->getContents(), 'Modules\\Files\\Poc') && ! str_starts_with($path, 'app/Modules/Files/Poc/')) {
            $mentions[] = $path;
        }
    }
    sort($mentions);
    expect($mentions)->toBe(['app/Modules/Files/FilesServiceProvider.php', 'routes/files-poc.php']);

    // The proof route is as protected as a real one: session, rate limit, tenant and a permission
    $routes = file_get_contents(base_path('routes/files-poc.php'));
    expect($routes)->toContain("'auth'")->toContain("'limit:api-authenticated'")->toContain("'tenant'")->toContain("'permission:work_orders.view'");
});

test('ARQ-09: no permission, role or route gives transversal access across tenants', function (): void {
    $forbidden = '/super|platform|impersonat|transversal|god_?mode|all_tenants/i';

    expect(array_filter(PermissionMatrix::codes(), fn (string $code): bool => preg_match($forbidden, $code) === 1))->toBe([])
        ->and(array_filter(PermissionMatrix::roles(), fn (string $role): bool => preg_match($forbidden, $role) === 1))->toBe([])
        ->and(array_filter(collect(Route::getRoutes()->getRoutes())->map->uri()->all(), fn (string $uri): bool => preg_match($forbidden, $uri) === 1))->toBe([]);
});

// ---------------------------------------------------------------------------------------------------------------------
// ADR-0014 item 5: the dependency graph, controllers, cache, storage keys and class names.
// ---------------------------------------------------------------------------------------------------------------------

/** @return list<string> php files of a directory (empty when it does not exist) */
function phpFiles(string $directory): array
{
    return is_dir($directory)
        ? array_map(fn ($file): string => $file->getPathname(), iterator_to_array((new Finder)->files()->in($directory)->name('*.php'), false))
        : [];
}

test('ARQ-11: modules depend on each other only along the graph of system-design.md 3.1 (Tenancy is the foundation every module may use)', function (): void {
    // Module => the modules it may call directly (the arrows of the diagram). Tenancy is allowed for all of them.
    $graph = [
        'Tenancy' => [],
        'Audit' => [],
        // Identity also uses Files (the company logo) and Notifications (the invitation e-mail): the dotted arrow of the diagram, as a call
        'Identity' => ['Audit', 'Files', 'Notifications'],
        'Files' => [],
        'Customers' => ['Audit'],
        'Catalog' => ['Audit'],
        // Workforce implements the TechnicianLifecycle contract of Identity and calls its user actions (deactivate, reactivate)
        'Workforce' => ['Identity', 'Audit'],
        // WorkOrders reads the user and the permissions of Identity (names of authors, `work_orders.*` scopes), the customers, the catalog and the
        // technicians, and implements the ports that Customers and Workforce declare (CustomerOrderGuard, TechnicianOrderGuard)
        'WorkOrders' => ['Identity', 'Files', 'Customers', 'Catalog', 'Workforce', 'Audit'],
        'Notifications' => [],
        // Reporting reads the orders through the visibility of the user, so it also knows the user and the permission checker
        'Reporting' => ['WorkOrders', 'Identity'],
        'Scheduling' => ['WorkOrders', 'Workforce'],
        'Quotes' => ['WorkOrders', 'Audit'],
        'Billing' => [],
    ];
    // The proof code of the delivery proofs reads the user and the permission checker.
    $proofCode = ['Modules/Files/Poc/'];

    $modules = array_map('basename', glob(app_path('Modules/*'), GLOB_ONLYDIR) ?: []);
    expect(array_diff($modules, array_keys($graph)))->toBe([], 'a module that is not in the graph: add it here and to system-design.md 3.1');

    $violations = [];
    foreach ($modules as $module) {
        foreach (phpFiles(app_path("Modules/$module")) as $path) {
            $relative = str_replace(app_path().'/', '', $path);
            if (collect($proofCode)->contains(fn (string $prefix): bool => str_starts_with($relative, $prefix))) {
                continue;
            }

            preg_match_all('/App\\\\Modules\\\\([A-Za-z]+)\\\\/', (string) file_get_contents($path), $found);
            foreach (array_unique($found[1]) as $used) {
                if ($used !== $module && $used !== 'Tenancy' && ! in_array($used, $graph[$module], true)) {
                    $violations[] = "$relative uses module $used";
                }
            }
        }
    }

    expect($violations)->toBe([]);
});

test('ARQ-12: controllers do not touch Eloquent or the database (they call an Action or a query object)', function (): void {
    // Importing the user model only to type `$request->user()` is the one allowed use of a model in a controller.
    $allowedModelImports = ['App\\Modules\\Identity\\Models\\User'];
    $forbidden = '/DB::|Illuminate\\\\Database\\\\|::query\(|::create\(|::find|::where|::firstOrFail|::updateOrCreate|->save\(|->update\(|->delete\(|->forceFill\(|new [A-Z][A-Za-z]*Model\b/';

    $controllers = [...phpFiles(app_path('Http/Controllers')), ...array_merge(...array_map(fn (string $dir): array => phpFiles($dir.'/Http/Controllers'), glob(app_path('Modules/*'), GLOB_ONLYDIR) ?: []))];
    expect($controllers)->not->toBeEmpty();

    $violations = [];
    foreach ($controllers as $path) {
        $source = (string) file_get_contents($path);
        $relative = str_replace(app_path().'/', '', $path);

        if (preg_match($forbidden, $source, $match) === 1) {
            $violations[] = "$relative uses [{$match[0]}]";
        }

        preg_match_all('/^use (App\\\\Modules\\\\[A-Za-z]+\\\\Models\\\\[A-Za-z]+);/m', $source, $imports);
        foreach ($imports[1] as $import) {
            if (! in_array($import, $allowedModelImports, true)) {
                $violations[] = "$relative imports the model $import";
            }
        }
    }

    expect($violations)->toBe([]);
});

test('ARQ-06: Cache and Redis are reached only through TenantCache, except the liveness keys and the framework limiters', function (): void {
    // file => why it may name the cache or Redis directly
    $allowed = [
        'Modules/Tenancy/TenantCache.php' => 'the wrapper itself: every key is t:{company_id}: or a registered g: key',
        'Support/Health/Heartbeat.php' => 'liveness marks of the scheduler and the worker: global, no tenant data, own TTL',
        'Support/Health/ReadinessChecker.php' => 'PING of the readiness check: no key is read or written',
    ];
    // Rate limiters (the RateLimiter facade and the Limit objects of Illuminate\Cache\RateLimiting, own Redis connection) and the
    // session are framework infrastructure with their own keys and databases: they are not the application cache.
    $pattern = '/\bCache::|\bRedis::|\bcache\(|Facades\\\\(Cache|Redis)\b|Illuminate\\\\(Contracts\\\\)?Cache\\\\(?!RateLimiting)|Illuminate\\\\(Contracts\\\\)?Redis\\\\|Illuminate\\\\Redis\b/';

    $found = [];
    foreach (phpFiles(app_path()) as $path) {
        if (preg_match($pattern, (string) file_get_contents($path)) === 1) {
            $found[] = str_replace(app_path().'/', '', $path);
        }
    }
    sort($found);
    $expected = array_keys($allowed);
    sort($expected);

    expect($found)->toBe($expected);
});

test('ARQ-10: object keys are built only by StorageKey, always under companies/{company_id}/', function (): void {
    $found = [];
    foreach (phpFiles(app_path()) as $path) {
        if (preg_match('#[\'"`]companies/#', (string) file_get_contents($path)) === 1) {
            $found[] = str_replace(app_path().'/', '', $path);
        }
    }

    // The only quoted literal of the prefix is in StorageKey (prose may mention the prefix without quote marks).
    $code = array_filter($found, fn (string $file): bool => $file !== 'Modules/Files/Storage/StorageKey.php');

    expect(array_values($code))->toBe([]);
});

test('there is no generic Helper, Util, Manager, Service or Handler class, and no helpers file', function (): void {
    $names = [];
    foreach (phpFiles(app_path()) as $path) {
        // The one exception: `Service` is the entity of the catalog (the `services` table of data-model.md 7.15, a service the company sells), not a layer
        if (str_ends_with($path, 'Modules/Catalog/Models/Service.php')) {
            continue;
        }
        $names[] = basename($path, '.php');
    }

    // A Manager with a domain name (SessionManager) is a responsibility; the bare word, or Helper and Utils anywhere, is not.
    $generic = array_filter($names, fn (string $name): bool => preg_match('/(Helpers?|Utils?|Utility)$/', $name) === 1
        || in_array($name, ['Manager', 'Service', 'Handler', 'Common', 'Misc', 'Base'], true));

    expect(array_values($generic))->toBe([])
        ->and(file_exists(app_path('helpers.php')))->toBeFalse()
        ->and(file_exists(app_path('Support/helpers.php')))->toBeFalse();
});

test('ARQ-07 (part): a job of a tenant never serializes models, only ids', function (): void {
    foreach (classesIn('Modules') as $class) {
        if (class_exists($class) && is_subclass_of($class, TenantAwareJob::class)) {
            expect(class_uses_recursive($class))->not->toHaveKey(SerializesModels::class, $class);
        }
    }

    expect(class_uses_recursive(TenantAwareJob::class))->not->toHaveKey(SerializesModels::class);
});
