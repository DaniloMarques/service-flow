<?php

use App\Modules\Identity\Rbac\PermissionMatrix;
use Illuminate\Support\Facades\Route;
use Tests\Support\OpenApiContract;

// every route of /api/v1 (and the CSRF cookie route) is compared to the contract, in both directions.
// The route NAME is the operationId, so a route cannot silently drift from the operation it implements.

const MUTATING_METHODS = ['POST', 'PUT', 'PATCH', 'DELETE'];

/** @return list<string> operationIds without a route yet (versioned list that only shrinks) */
function notImplemented(): array
{
    return require __DIR__.'/../../Support/openapi-not-implemented.php';
}

/** The key of an operation by method and path, with the parameter names erased: {work_order_id} and {workOrder} match. */
function operationKey(string $method, string $uri): string
{
    return $method.' '.preg_replace('/\{[^}]+\}/', '{}', $uri);
}

/**
 * The three ways the versioned list can be wrong, for any set of operations (so the check itself can be tested).
 *
 * @param  list<string>  $implemented  operationIds that have a route
 * @param  list<string>  $contract  operationIds of the contract
 * @param  list<string>  $list  operationIds declared as not implemented
 * @return array{forgotten: list<string>, implementedButListed: list<string>, unknown: list<string>}
 */
function listDrift(array $implemented, array $contract, array $list): array
{
    $withoutRoute = array_values(array_diff($contract, $implemented));

    return [
        'forgotten' => array_values(array_diff($withoutRoute, $list)),
        'implementedButListed' => array_values(array_intersect($list, $implemented)),
        'unknown' => array_values(array_diff($list, $contract)),
    ];
}

/**
 * @return list<array{route: Illuminate\Routing\Route, method: string, key: string, middleware: list<string>}>
 */
function apiRoutes(): array
{
    $routes = [];

    foreach (Route::getRoutes()->getRoutes() as $route) {
        if (! str_starts_with($route->uri(), 'api/v1/') && $route->uri() !== 'sanctum/csrf-cookie') {
            continue;
        }

        foreach (array_diff($route->methods(), ['HEAD', 'OPTIONS']) as $method) {
            $routes[] = [
                'route' => $route,
                'method' => $method,
                'key' => operationKey($method, $route->uri()),
                'middleware' => array_map(fn ($m): string => is_string($m) ? $m : 'closure', $route->gatherMiddleware()),
            ];
        }
    }

    return $routes;
}

test('the contract is mounted and the list of operations without a route names only operations the contract has', function (): void {
    expect(OpenApiContract::available())->toBeTrue(OpenApiContract::path());

    $operations = OpenApiContract::operations();
    expect($operations)->toHaveCount(91);

    $list = notImplemented();
    expect(array_diff($list, array_keys($operations)))->toBe([], 'the list names an operation that does not exist in the contract')
        ->and(array_unique($list))->toHaveCount(count($list), 'an operationId is listed twice');
});

test('every route under /api/v1 is an operation of the contract: method, path and operationId (the route name)', function (): void {
    $byKey = [];
    foreach (OpenApiContract::operations() as $operation) {
        $byKey[operationKey($operation['method'], $operation['uri'])] = $operation;
    }

    $orphans = [];
    $misnamed = [];

    foreach (apiRoutes() as $entry) {
        $operation = $byKey[$entry['key']] ?? null;

        if ($operation === null) {
            $orphans[] = $entry['key'];
        } elseif ($entry['route']->getName() !== $operation['operationId']) {
            $misnamed[] = $entry['key'].' is named ['.$entry['route']->getName().'], the contract says ['.$operation['operationId'].']';
        }
    }

    expect($orphans)->toBe([], 'routes without an operation in the contract (a route is not done before its contract)')
        ->and($misnamed)->toBe([]);
});

test('the operations without a route are exactly the versioned list: none forgotten, none implemented outside the list', function (): void {
    $implemented = array_values(array_filter(array_map(fn (array $entry): ?string => $entry['route']->getName(), apiRoutes())));
    $contract = array_keys(OpenApiContract::operations());

    $drift = listDrift($implemented, $contract, notImplemented());

    expect($drift['forgotten'])->toBe([], 'contract operations without a route that are not in tests/Support/openapi-not-implemented.php (an operation was forgotten, or the list is stale)')
        ->and($drift['implementedButListed'])->toBe([], 'operations that have a route but are still in tests/Support/openapi-not-implemented.php (remove the line)')
        ->and($drift['unknown'])->toBe([]);

    // The list of the operations of the contract that have no route yet.
    expect(count($implemented))->toBe(count($contract) - count(notImplemented()));
});

test('security: public operations have no `auth`, the others have `auth` and `tenant`, CSRF follows the method, the permission is the route middleware', function (): void {
    $byKey = [];
    foreach (OpenApiContract::operations() as $operation) {
        $byKey[operationKey($operation['method'], $operation['uri'])] = $operation;
    }

    $problems = [];

    foreach (apiRoutes() as $entry) {
        $operation = $byKey[$entry['key']] ?? null;
        if ($operation === null) {
            continue; // reported by the previous test
        }

        $middleware = $entry['middleware'];
        $label = $operation['operationId'];
        $signedIn = in_array('sessionCookie', $operation['security'], true);

        if ($signedIn !== in_array('auth', $middleware, true)) {
            $problems[] = "$label: the contract ".($signedIn ? 'requires' : 'does not require').' a session, the route differs';
        }
        if ($signedIn !== in_array('tenant', $middleware, true)) {
            $problems[] = "$label: the tenant middleware does not follow the session";
        }
        if (in_array('csrfHeader', $operation['security'], true) !== in_array($entry['method'], MUTATING_METHODS, true)) {
            $problems[] = "$label: csrfHeader and the HTTP method disagree";
        }

        $permissionMiddleware = array_values(array_filter($middleware, fn (string $m): bool => str_starts_with($m, 'permission:')));
        $declared = $operation['permission'];

        if ($declared === 'public' || str_starts_with($declared, 'none')) {
            if ($permissionMiddleware !== []) {
                $problems[] = "$label: the contract asks for no permission, the route has ".implode(',', $permissionMiddleware);
            }
        } elseif (preg_match('/^[a-z_]+\.[a-z_]+$/', $declared) === 1) {
            if (! PermissionMatrix::has($declared)) {
                $problems[] = "$label: permission [$declared] is not in the matrix";
            }
            if ($permissionMiddleware !== ["permission:$declared"]) {
                $problems[] = "$label: the contract asks for [$declared], the route has [".implode(',', $permissionMiddleware).']';
            }
        }
        // "a | b" and per-action permissions are decided by the Policy of the order, after the 404: the route carries `permission-any` with every
        // permission the contract names for the operation, so it keeps out whoever holds none of them and never names one that is not in the contract
        elseif (str_contains($declared, '|') || str_starts_with($declared, 'por action')) {
            $named = array_values(array_unique(array_map(fn (string $m): string => $m, array_filter(explode(' ', str_replace(['|', ':', ','], ' ', $declared)), fn (string $word): bool => preg_match('/^[a-z_]+\.[a-z_]+$/', $word) === 1))));
            $anyMiddleware = array_values(array_filter($middleware, fn (string $m): bool => str_starts_with($m, 'permission-any:')));
            $carried = $anyMiddleware === [] ? [] : explode(',', substr($anyMiddleware[0], strlen('permission-any:')));
            sort($named);
            sort($carried);
            if ($carried !== $named) {
                $problems[] = "$label: the contract names [".implode(',', $named).'], the route carries ['.implode(',', $carried).']';
            }
        }
    }

    expect($problems)->toBe([]);
});

test('the checks are not vacuous: a forgotten operation, an implemented one still listed and an unknown one are each reported', function (): void {
    $contract = ['login', 'listCustomers', 'createCustomer'];

    expect(listDrift(['login'], $contract, ['listCustomers']))->toBe(['forgotten' => ['createCustomer'], 'implementedButListed' => [], 'unknown' => []])
        ->and(listDrift(['login', 'listCustomers'], $contract, ['listCustomers', 'createCustomer']))->toBe(['forgotten' => [], 'implementedButListed' => ['listCustomers'], 'unknown' => []])
        ->and(listDrift(['login'], $contract, ['listCustomers', 'createCustomer', 'deleteEverything']))->toBe(['forgotten' => [], 'implementedButListed' => [], 'unknown' => ['deleteEverything']]);

    // A route that the contract does not know is seen as an orphan by the route scan.
    Route::get('api/v1/phantom', fn () => 'x')->name('phantom');
    $keys = array_column(apiRoutes(), 'key');
    $contractKeys = array_map(fn (array $o): string => operationKey($o['method'], $o['uri']), OpenApiContract::operations());

    expect(array_values(array_diff($keys, $contractKeys)))->toBe(['GET api/v1/phantom']);
});
