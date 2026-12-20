<?php

use App\Modules\Files\FilesServiceProvider;
use App\Modules\Identity\Jobs\SendPasswordResetMail;
use App\Modules\Identity\Rbac\PermissionMatrix;
use App\Modules\Tenancy\Concerns\BelongsToTenant;
use App\Modules\Tenancy\Jobs\TenantAwareJob;
use App\Support\Queue\HeartbeatJob;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Symfony\Component\Finder\Finder;

// ARQ-04, ARQ-05 (scope escapes, raw SQL, named connections), ARQ-07, ARQ-08, ARQ-09 and the module dependency rules of ADR-0014, over the source code.

arch('Tenancy (foundation) does not depend on Identity or Audit')
    ->expect('App\Modules\Tenancy')
    ->not->toUse(['App\Modules\Identity', 'App\Modules\Audit']);

arch('Audit depends on Tenancy only')
    ->expect('App\Modules\Audit')
    ->not->toUse('App\Modules\Identity');

arch('Files (outside the proof code) depends on Tenancy and Support only')
    ->expect('App\Modules\Files')
    ->not->toUse(['App\Modules\Identity', 'App\Modules\Audit'])
    ->ignoring('App\Modules\Files\Poc');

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
    $patterns = '/withoutGlobalScopes?\(|DB::(table|select|selectOne|insert|update|delete|statement|unprepared|connection)\(|User::query\(/';

    // file => why it may use them
    $allowed = [
        'Support/Database/Rls.php' => 'migration helper (DDL as sf_owner)',
        'Support/Health/ReadinessChecker.php' => 'select 1, no tenant data',
        'Modules/Tenancy/Actions/NextCounterValue.php' => 'the atomic counter statement (data-model.md 5.1)',
        'Modules/Identity/Rbac/PermissionCatalog.php' => 'global permission catalog upsert, on the connection of the migration (sf_owner); the only place that names a connection',
        'Modules/Identity/Models/CompanyUser.php' => 'ofAccount(): login lists the links of one account (policy user_id branch)',
        'Modules/Identity/Actions/RegisterCompany.php' => 'User::query() creates the owner account (users is global)',
        'Modules/Identity/Actions/SignUpCompany.php' => 'User::query() reads the owner just created (users is global)',
        'Modules/Identity/Auth/AccountDirectory.php' => 'the one reader of accounts before a tenant exists: by e-mail, login and reset (users is global)',
        'Modules/Identity/Http/Middleware/RestoreRememberedSession.php' => 'User::query() loads the account of a valid device token (users is global)',
        'Modules/Identity/Jobs/SendPasswordResetMail.php' => 'no tenant job: reads the account by id (users is global)',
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

test('ARQ-08: every route is public by an explicit list, signed in by an explicit list, or has auth, tenant and permission middleware', function (): void {
    // Public routes (BR-PER-01): the closed list of auth-authz.md 1 that exists so far, plus health and the CSRF cookie.
    $public = [
        'api/health/live', 'api/health/ready', 'sanctum/csrf-cookie', 'up',
        'api/v1/auth/login', 'api/v1/auth/register-company', 'api/v1/auth/forgot-password', 'api/v1/auth/reset-password',
    ];
    // Signed in, no specific permission: "apenas usuario autenticado" in the contract. Still auth + tenant + limit.
    $signedInOnly = [
        'api/v1/auth/logout', 'api/v1/auth/me', 'api/v1/auth/me/password', 'api/v1/auth/session/keep-alive',
    ];
    $unprotected = [];

    foreach (Route::getRoutes() as $route) {
        if (in_array($route->uri(), $public, true)) {
            continue;
        }

        $middleware = collect($route->gatherMiddleware())->map(fn ($m) => is_string($m) ? $m : 'closure');
        $hasPermission = $middleware->contains(fn (string $m): bool => str_starts_with($m, 'permission:'));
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
