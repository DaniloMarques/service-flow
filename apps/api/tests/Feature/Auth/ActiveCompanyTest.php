<?php

use App\Modules\Identity\Models\CompanyUser;
use App\Modules\Identity\Models\Role;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Route;
use Tests\Support\Browser;
use Tests\Support\OpenApiContract;
use Tests\Support\ResetValkey;
use Tests\Support\Sql;
use Tests\Support\Tenants;

// ActiveCompanyResolver with real sessions (auth-authz.md 8), ISO-43 with real logins in process, ISO-54, BR-TEN-10.
// The same cycle through Nginx and PHP-FPM is in tests/Stack.

uses(DatabaseTransactions::class);

beforeEach(function (): void {
    ResetValkey::sessionsAndLimits();
    $this->a = Tenants::create('Empresa A');
    $this->b = Tenants::create('Empresa B');

    Route::middleware(['stateful', 'auth', 'tenant'])->get('/api/v1/__probe/whoami', fn () => response()->json([
        'context' => app(TenantContext::class)->idOrNull(),
        'database' => Sql::session()['company'],
        'roles_visible' => Role::query()->count(),
    ]));
    Route::middleware(['stateful', 'auth', 'tenant'])->get('/api/v1/__probe/explode', fn () => throw new RuntimeException('boom'));
});

test('the active company is the one of the active link, written to the session at login', function (): void {
    $browser = new Browser($this);
    $login = $browser->login($this->a->owner->email, 'fictitious-password-123');

    $login->assertJsonPath('data.company.id', $this->a->id());
    $browser->get('/api/v1/__probe/whoami')->assertOk()->assertExactJson(['context' => $this->a->id(), 'database' => $this->a->id(), 'roles_visible' => 5]);
});

test('company_id from the client never selects the tenant (ISO-19) and the session cannot point at a foreign company', function (): void {
    $browser = new Browser($this);
    $browser->login($this->a->owner->email, 'fictitious-password-123');

    $browser->get('/api/v1/__probe/whoami?company_id='.$this->b->id(), ['X-Company-Id' => $this->b->id()])
        ->assertOk()->assertJsonPath('context', $this->a->id());
    $browser->post('/api/v1/auth/session/keep-alive', ['company_id' => $this->b->id()])->assertOk();
});

test('ISO-43 with real logins: alternating users of A and B, an exception in between, and no tenant ever leaks', function (): void {
    $alice = new Browser($this);
    $bob = new Browser($this);
    $alice->login($this->a->owner->email, 'fictitious-password-123');
    $bob->login($this->b->owner->email, 'fictitious-password-123');

    $trace = [];
    foreach ([[$alice, $this->a], [$bob, $this->b], [$alice, $this->a], [$bob, $this->b]] as $i => [$browser, $tenant]) {
        $response = $browser->get('/api/v1/__probe/whoami')->assertOk();
        $trace[] = [$response->json('context'), $response->json('database')];
        expect($response->json('context'))->toBe($tenant->id())->and($response->json('database'))->toBe($tenant->id());
        // between two requests the database session holds no tenant
        expect(Sql::session())->toBe(['company' => '', 'user' => '']);

        if ($i === 1) {
            $browser->get('/api/v1/__probe/explode')->assertStatus(500)->assertJsonPath('code', 'internal_error');
            expect(Sql::session())->toBe(['company' => '', 'user' => ''])->and(app(TenantContext::class)->idOrNull())->toBeNull();
        }
    }

    // The unauthenticated request after all of this sees nothing
    (new Browser($this))->get('/api/v1/__probe/whoami')->assertUnauthorized();
    expect(Sql::session())->toBe(['company' => '', 'user' => '']);
});

test('a 500 never exposes the exception, the class or the trace', function (): void {
    $browser = new Browser($this);
    $browser->login($this->a->owner->email, 'fictitious-password-123');

    $response = $browser->get('/api/v1/__probe/explode');

    $response->assertStatus(500)->assertHeader('Content-Type', 'application/problem+json')->assertJsonStructure(['type', 'title', 'status', 'code', 'request_id']);
    OpenApiContract::assertResponse($response, 'GET', '/auth/me', 500);
    expect($response->getContent())->not->toContain('boom')->not->toContain('RuntimeException')->not->toContain('/var/www');
});

test('ISO-54: the same account in A and B; deactivating the link in A ends the A session, the account stays valid in B', function (): void {
    $account = $this->a->addMember('dispatcher');
    $this->b->run(fn () => CompanyUser::query()->create(['user_id' => $account->getKey(), 'role_key' => 'technician']));

    $session = new Browser($this);
    $login = $session->login($account->email, 'password');
    $login->assertOk();
    $active = $login->json('data.company.id');
    expect(collect($login->json('data.memberships'))->pluck('company_id')->all())->toContain($this->a->id(), $this->b->id());
    OpenApiContract::assertResponse($login, 'POST', '/auth/login', 200);

    $inactive = $active === $this->a->id() ? $this->a : $this->b;
    $other = $inactive === $this->a ? $this->b : $this->a;
    $inactive->run(fn () => CompanyUser::query()->where('user_id', $account->getKey())->update(['status' => 'inactive', 'deactivated_at' => now()]));

    $session->get('/api/v1/auth/me')->assertUnauthorized()->assertJsonPath('code', 'session_revoked');

    $again = new Browser($this);
    $again->login($account->email, 'password')->assertOk()->assertJsonPath('data.company.id', $other->id());
});

test('with several active links the most recently joined one is opened (documented proposal)', function (): void {
    $account = $this->a->addMember('technician');
    $this->b->run(fn () => CompanyUser::query()->create(['user_id' => $account->getKey(), 'role_key' => 'dispatcher', 'joined_at' => now()->addMinute()]));

    (new Browser($this))->login($account->email, 'password')->assertOk()->assertJsonPath('data.company.id', $this->b->id())->assertJsonPath('data.membership.role_key', 'dispatcher');
});
