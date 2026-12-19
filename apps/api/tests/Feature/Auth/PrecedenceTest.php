<?php

use App\Modules\Identity\Models\Role;
use App\Support\Http\Problem;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Tests\Support\Browser;
use Tests\Support\ResetValkey;
use Tests\Support\Tenants;

// the order of errors, 429, 419, 401, 404, 403, 409, 422, with the real middleware stack
// (stateful group, real CSRF, real Valkey) on a probe route, plus the order of the resolved middleware itself.

uses(DatabaseTransactions::class);

beforeEach(function (): void {
    ResetValkey::sessionsAndLimits();
    $this->a = Tenants::create('Empresa A');
    $this->b = Tenants::create('Empresa B');
    $this->technician = $this->a->addMember('technician');
    $this->admin = $this->a->addMember('administrator');
    $this->foreignRole = $this->b->run(fn () => Role::query()->where('key', 'owner')->value('id'));
    $this->ownRole = $this->a->run(fn () => Role::query()->where('key', 'owner')->value('id'));

    // A probe resource route: limiter (by IP, before the session), auth, tenant, bindings, permission, then the action.
    RateLimiter::for('probe', fn (Request $request): Limit => Limit::perMinute(1000)->by('probe:'.$request->ip()));
    config(['serviceflow.rate_limit_routes' => [...config('serviceflow.rate_limit_routes'), 'probe.close' => ['probe']]]);
    Route::middleware(['stateful', 'auth', 'limit:api-authenticated', 'tenant', 'permission:users.manage'])
        ->put('/api/v1/__probe/roles/{role}', function (Request $request, Role $role) {
            // $role was resolved by route model binding: an id of another tenant is a 404 before any permission check
            // 409 is decided on state, before the fields of the action are validated (422)
            if ($request->query('state') === 'conflict') {
                return Problem::response($request, 409, 'invalid_status_transition', 'Conflito', 'Estado atual diferente do esperado.');
            }
            $request->validate(['note' => ['required', 'string', 'min:10']]);

            return response()->noContent();
        })->name('probe.close');
    Route::getRoutes()->refreshNameLookups();
});

/**
 * Each case: who is acting, what is wrong, and the single status that must win.
 * Everything listed as wrong is wrong at the same time; only the highest ranked failure may answer.
 */
dataset('precedence', [
    '429 wins over everything' => [['limited' => true, 'token' => false, 'signed_in' => false, 'role' => 'technician', 'resource' => 'foreign', 'state' => 'conflict', 'body' => 'bad'], 429],
    '419 wins over 401, 404, 403, 409, 422' => [['token' => false, 'signed_in' => false, 'role' => 'technician', 'resource' => 'foreign', 'state' => 'conflict', 'body' => 'bad'], 419],
    '401 wins over 404, 403, 409, 422' => [['token' => true, 'signed_in' => false, 'role' => 'technician', 'resource' => 'foreign', 'state' => 'conflict', 'body' => 'bad'], 401],
    '404 wins over 403, 409, 422' => [['token' => true, 'signed_in' => true, 'role' => 'technician', 'resource' => 'foreign', 'state' => 'conflict', 'body' => 'bad'], 404],
    '403 wins over 409, 422' => [['token' => true, 'signed_in' => true, 'role' => 'technician', 'resource' => 'own', 'state' => 'conflict', 'body' => 'bad'], 403],
    '409 wins over 422' => [['token' => true, 'signed_in' => true, 'role' => 'administrator', 'resource' => 'own', 'state' => 'conflict', 'body' => 'bad'], 409],
    '422 when only the fields are wrong' => [['token' => true, 'signed_in' => true, 'role' => 'administrator', 'resource' => 'own', 'state' => 'ok', 'body' => 'bad'], 422],
    '204 when nothing is wrong' => [['token' => true, 'signed_in' => true, 'role' => 'administrator', 'resource' => 'own', 'state' => 'ok', 'body' => 'good'], 204],
]);

it('answers the highest ranked failure', function (array $case, int $expected): void {
    $browser = new Browser($this);
    $user = $case['role'] === 'administrator' ? $this->admin : $this->technician;

    if ($case['signed_in']) {
        $browser->login($user->email, 'password')->assertOk();
    } else {
        $browser->csrf();
    }

    if (($case['limited'] ?? false) === true) {
        RateLimiter::for('probe', fn (Request $request): Limit => Limit::perMinute(1)->by('probe:'.$request->ip()));
        $browser->put('/api/v1/__probe/roles/'.$this->ownRole, ['note' => 'long enough note']);
    }

    $headers = $case['token'] ? [] : ['X-XSRF-TOKEN' => ''];
    $role = $case['resource'] === 'foreign' ? $this->foreignRole : $this->ownRole;
    $body = $case['body'] === 'bad' ? ['note' => 'x'] : ['note' => 'a note that is long enough'];

    $response = $browser->put("/api/v1/__probe/roles/$role?state={$case['state']}", $body, $headers);

    expect($response->getStatusCode())->toBe($expected);
    if ($expected !== 204) {
        $response->assertHeader('Content-Type', 'application/problem+json')->assertJsonStructure(['type', 'title', 'status', 'code', 'request_id']);
    }
})->with('precedence');

test('429 carries Retry-After, retry_after_seconds and happens before the CSRF check on the real login route', function (): void {
    config(['serviceflow.rate_limits.login_per_email_ip_per_minute' => 2]);
    $browser = new Browser($this);
    $browser->csrf();

    foreach (range(1, 2) as $i) {
        $browser->post('/api/v1/auth/login', ['email' => 'nobody@example.test', 'password' => 'wrong-password-123'])->assertStatus(422);
    }

    // Third attempt: no token, no valid anything, and still 429 (not 419)
    $limited = $browser->post('/api/v1/auth/login', ['email' => 'nobody@example.test', 'password' => 'wrong-password-123'], ['X-XSRF-TOKEN' => '']);
    $limited->assertStatus(429)->assertHeader('Retry-After')->assertJsonPath('code', 'rate_limited');
    expect($limited->json('retry_after_seconds'))->toBe((int) $limited->headers->get('Retry-After'))->toBeBetween(1, 60);
});

test('the resolved middleware order of a protected route is the order of the precedence', function (): void {
    $route = Route::getRoutes()->getByName('probe.close');
    $resolved = collect(app('router')->gatherRouteMiddleware($route))
        ->map(fn ($m) => is_string($m) ? $m : 'closure')
        ->map(fn (string $m) => class_basename(explode(':', $m)[0]))
        ->values()->all();

    $position = fn (string $name): int => array_search($name, $resolved, true);

    expect($position('ApplyRouteRateLimits'))->toBeLessThan($position('EncryptCookies'))
        ->and($position('EncryptCookies'))->toBeLessThan($position('StartApiSession'))
        ->and($position('StartApiSession'))->toBeLessThan($position('PreventRequestForgery'))
        ->and($position('PreventRequestForgery'))->toBeLessThan($position('RestoreRememberedSession'))
        ->and($position('RestoreRememberedSession'))->toBeLessThan($position('EnforceSessionLimits'))
        ->and($position('EnforceSessionLimits'))->toBeLessThan($position('Authenticate'))
        ->and($position('Authenticate'))->toBeLessThan($position('ApplyAuthenticatedRateLimit'))
        ->and($position('ApplyAuthenticatedRateLimit'))->toBeLessThan($position('ApplyTenantContext'))
        ->and($position('ApplyTenantContext'))->toBeLessThan($position('SubstituteBindings'))
        ->and($position('SubstituteBindings'))->toBeLessThan($position('RequirePermission'));
});
