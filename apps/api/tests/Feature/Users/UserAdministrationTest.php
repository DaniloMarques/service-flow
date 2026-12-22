<?php

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Contracts\TechnicianLifecycle;
use App\Modules\Identity\Models\CompanyUser;
use App\Modules\Identity\Models\RememberToken;
use App\Modules\Identity\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Browser;
use Tests\Support\OpenApiContract;
use Tests\Support\ResetValkey;
use Tests\Support\SignedIn;
use Tests\Support\Tenants;

// US-TEN-09 (AC-TEN-09-01, 02), US-TEN-10 (AC-TEN-10-01..03) and the listing of users (ISO-66). Roles of the fixture: owner,
// administrator, a second administrator, dispatcher and technician in A; one account of each kind in B.

uses(DatabaseTransactions::class);

beforeEach(function (): void {
    ResetValkey::sessionsAndLimits();
    $this->a = Tenants::create('Empresa A');
    $this->b = Tenants::create('Empresa B');
    foreach (['administrator', 'dispatcher', 'technician'] as $role) {
        $this->a->addMember($role);
        $this->b->addMember($role);
    }
    // a second administrator, to prove that an Administrator cannot act on a peer
    $this->admin2 = $this->a->run(function (): User {
        $user = User::factory()->create(['name' => 'Segundo Admin']);
        CompanyUser::query()->create(['user_id' => $user->getKey(), 'role_key' => 'administrator']);

        return $user;
    });
    $this->users = ['owner' => $this->a->owner, 'administrator' => $this->a->members['administrator'], 'admin2' => $this->admin2, 'dispatcher' => $this->a->members['dispatcher'], 'technician' => $this->a->members['technician']];
});

/** A technician lifecycle that has orders and profiles, to prove the 409 with the list before the orders exist. */
function technicianLifecycle(array $orders = [], array $profiles = []): object
{
    return new class($orders, $profiles) implements TechnicianLifecycle
    {
        public array $deactivated = [];

        public array $reactivated = [];

        public function __construct(private array $orders, private array $profiles) {}

        public function profileIds(array $userIds): array
        {
            return array_intersect_key($this->profiles, array_flip($userIds));
        }

        public function activeOrders(string $userId): array
        {
            return ['orders' => $this->orders[$userId] ?? [], 'total' => count($this->orders[$userId] ?? [])];
        }

        public function lockProfile(string $userId): void {}

        public function deactivateProfile(string $userId): void
        {
            $this->deactivated[] = $userId;
        }

        public function reactivateProfile(string $userId): void
        {
            $this->reactivated[] = $userId;
        }

        public function restrictToProfiles(Builder $members, bool $withProfile): void
        {
            $withProfile ? $members->whereIn('company_user.user_id', array_keys($this->profiles)) : $members->whereNotIn('company_user.user_id', array_keys($this->profiles));
        }
    };
}

test('AC-TEN-09-01: the list shows the members of the company, the roles without users.view get 403', function (): void {
    $owner = SignedIn::as($this, $this->a, 'owner');

    $response = $owner->get('/api/v1/users');

    $response->assertOk()->assertJsonPath('meta.total', 5);
    OpenApiContract::assertOperation($response, 'listUsers');
    $rows = collect($response->json('data'))->keyBy('id');
    expect($rows[(string) $this->a->owner->getKey()])->toMatchArray(['role_key' => 'owner', 'status' => 'active', 'deactivated_at' => null, 'technician_id' => null, 'is_current_user' => true])
        ->and($rows[(string) $this->users['technician']->getKey()]['is_current_user'])->toBeFalse()
        ->and(array_keys($response->json('data.0')))->toBe(['id', 'name', 'email', 'role_key', 'status', 'joined_at', 'deactivated_at', 'technician_id', 'is_current_user'])
        ->and(json_encode($response->json()))->not->toContain('password')->not->toContain('remember_token');

    foreach (['dispatcher', 'technician'] as $role) {
        $forbidden = SignedIn::as($this, $this->a, $role)->get('/api/v1/users');
        $forbidden->assertForbidden();
        OpenApiContract::assertOperation($forbidden, 'listUsers', 403);
    }
    SignedIn::as($this, $this->a, 'administrator')->get('/api/v1/users')->assertOk();
});

test('ISO-66: the list never shows the members of B, and a search for an e-mail that exists only in B finds nothing', function (): void {
    $owner = SignedIn::as($this, $this->a, 'owner');
    $ofB = $this->b->members['dispatcher'];

    expect(collect($owner->get('/api/v1/users?status=all')->json('data'))->pluck('id')->all())->not->toContain((string) $ofB->getKey())
        ->and($owner->get('/api/v1/users?search='.urlencode($ofB->email))->json('data'))->toBe([])
        ->and($owner->get('/api/v1/users?search='.urlencode($ofB->name))->json('data'))->toBe([]);
});

test('the list filters by search, role, state and profile, sorts, and pages', function (): void {
    $owner = SignedIn::as($this, $this->a, 'owner');
    $this->a->run(fn () => $this->users['technician']->forceFill(['name' => 'Zeca Técnico'])->save());
    $owner->post('/api/v1/users/'.$this->users['dispatcher']->getKey().'/deactivate')->assertOk();

    $names = fn (string $query): array => collect($owner->get("/api/v1/users$query")->json('data'))->pluck('name')->all();

    expect($names('?search=zeca'))->toBe(['Zeca Técnico'])
        ->and($names('?search='.strtoupper($this->users['technician']->email)))->toBe(['Zeca Técnico'])
        ->and($names('?role=technician'))->toBe(['Zeca Técnico'])
        ->and($names(''))->toHaveCount(4) // the default is the active ones
        ->and($names('?status=inactive'))->toBe([$this->users['dispatcher']->name])
        ->and($names('?status=all'))->toHaveCount(5)
        ->and($names('?sort=-name&status=all')[0])->toBe('Zeca Técnico')
        ->and($names('?per_page=2&page=3&status=all'))->toHaveCount(1)
        // nobody has a technician profile yet
        ->and($names('?has_technician_profile=true'))->toBe([])
        ->and($names('?has_technician_profile=false'))->toHaveCount(4);

    $owner->get('/api/v1/users?role=emperor')->assertStatus(422)->assertJsonPath('errors.role.0.code', 'invalid_choice');
    $owner->get('/api/v1/users?sort=password')->assertStatus(422);
    OpenApiContract::assertOperation($owner->get('/api/v1/users?status=deleted'), 'listUsers', 422);
});

test('the technician profile of a user is shown in the list and in the detail', function (): void {
    $profile = (string) Str::uuid7();
    app()->instance(TechnicianLifecycle::class, technicianLifecycle(profiles: [(string) $this->users['technician']->getKey() => $profile]));
    $owner = SignedIn::as($this, $this->a, 'owner');

    $row = collect($owner->get('/api/v1/users')->json('data'))->firstWhere('id', (string) $this->users['technician']->getKey());
    $detail = $owner->get('/api/v1/users/'.$this->users['technician']->getKey());

    expect($row['technician_id'])->toBe($profile)->and($detail->json('data.technician_id'))->toBe($profile);
    OpenApiContract::assertOperation($detail, 'getUser');
});

test('getUser: the id of a member of B, an unknown id and a malformed id are all 404; roles without users.view get 403 first', function (): void {
    $owner = SignedIn::as($this, $this->a, 'owner');
    $ofB = (string) $this->b->members['technician']->getKey();

    foreach ([$ofB, (string) Str::uuid7(), 'not-a-uuid'] as $id) {
        $notFound = $owner->get("/api/v1/users/$id");
        $notFound->assertNotFound()->assertJsonPath('code', 'not_found');
        OpenApiContract::assertOperation($notFound, 'getUser', 404);
    }
    SignedIn::as($this, $this->a, 'technician')->get("/api/v1/users/$ofB")->assertForbidden();
    $owner->get('/api/v1/users/'.$this->users['dispatcher']->getKey())->assertOk()->assertJsonPath('data.email', $this->users['dispatcher']->email);
});

test('AC-TEN-09-01: who may change the role of whom', function (string $who, string $target, string $role, int $status): void {
    $browser = SignedIn::as($this, $this->a, $who);
    $before = $this->a->run(fn () => CompanyUser::query()->where('user_id', $this->users[$target]->getKey())->value('role_key'));

    $response = $browser->put('/api/v1/users/'.$this->users[$target]->getKey().'/role', ['role_key' => $role]);

    $response->assertStatus($status);
    OpenApiContract::assertOperation($response, 'changeUserRole');
    $after = $this->a->run(fn () => CompanyUser::query()->where('user_id', $this->users[$target]->getKey())->value('role_key'));
    expect($after)->toBe($status === 200 ? $role : $before);
    if ($status === 200) {
        $response->assertJsonPath('data.role_key', $role);
    }
})->with([
    'owner makes an administrator a dispatcher' => ['owner', 'administrator', 'dispatcher', 200],
    'owner makes a dispatcher an administrator' => ['owner', 'dispatcher', 'administrator', 200],
    'administrator makes a dispatcher a technician' => ['administrator', 'dispatcher', 'technician', 200],
    'administrator cannot touch another administrator' => ['administrator', 'admin2', 'dispatcher', 403],
    'administrator cannot make anyone an administrator' => ['administrator', 'dispatcher', 'administrator', 403],
    'administrator cannot touch the owner' => ['administrator', 'owner', 'dispatcher', 403],
    'the owner cannot be demoted, not even by the owner' => ['owner', 'owner', 'dispatcher', 403],
    'a dispatcher cannot change roles' => ['dispatcher', 'technician', 'dispatcher', 403],
    'a technician cannot change roles' => ['technician', 'dispatcher', 'technician', 403],
]);

test('the 403 of the role change carries the code of the rule that stopped it', function (): void {
    $admin = SignedIn::as($this, $this->a, 'administrator');
    $owner = SignedIn::as($this, $this->a, 'owner');

    $admin->put('/api/v1/users/'.$this->users['owner']->getKey().'/role', ['role_key' => 'dispatcher'])->assertForbidden()->assertJsonPath('code', 'owner_protected');
    $owner->put('/api/v1/users/'.$this->users['owner']->getKey().'/role', ['role_key' => 'dispatcher'])->assertForbidden()->assertJsonPath('code', 'owner_protected');
    $admin->put('/api/v1/users/'.$this->users['admin2']->getKey().'/role', ['role_key' => 'dispatcher'])->assertForbidden()->assertJsonPath('code', 'role_hierarchy_violation');
    $admin->put('/api/v1/users/'.$this->users['dispatcher']->getKey().'/role', ['role_key' => 'administrator'])->assertForbidden()->assertJsonPath('code', 'role_hierarchy_violation');
    OpenApiContract::assertOperation($admin->put('/api/v1/users/'.$this->users['admin2']->getKey().'/role', ['role_key' => 'dispatcher']), 'changeUserRole', 403);
    SignedIn::as($this, $this->a, 'dispatcher')->put('/api/v1/users/'.$this->users['technician']->getKey().'/role', ['role_key' => 'dispatcher'])->assertForbidden()->assertJsonPath('code', 'forbidden');
});

test('changing a role: 422 for owner, customer or nothing, the new role holds on the next request, the event is recorded, the same role records nothing', function (): void {
    $owner = SignedIn::as($this, $this->a, 'owner');
    $dispatcher = SignedIn::as($this, $this->a, 'dispatcher');
    $path = '/api/v1/users/'.$this->users['dispatcher']->getKey().'/role';

    foreach (['owner', 'customer', 'root'] as $role) {
        $owner->put($path, ['role_key' => $role])->assertStatus(422)->assertJsonPath('errors.role_key.0.code', 'invalid_choice');
    }
    OpenApiContract::assertOperation($owner->put($path, []), 'changeUserRole', 422);
    $owner->put($path, ['role_key' => 'technician', 'company_id' => $this->b->id()])->assertStatus(422);

    $dispatcher->get('/api/v1/auth/me')->assertJsonPath('data.membership.role_key', 'dispatcher');
    $owner->put($path, ['role_key' => 'administrator'])->assertOk();
    // no new login: the permissions are read again on every request
    $dispatcher->get('/api/v1/users')->assertOk();
    $owner->put($path, ['role_key' => 'administrator'])->assertOk();

    $this->a->run(function (): void {
        $events = AuditLog::query()->where('event_type', 'user.role_changed')->get();
        expect($events)->toHaveCount(1)->and($events[0]->entity_id)->toBe((string) $this->users['dispatcher']->getKey())
            ->and($events[0]->changes['role_key'])->toEqual(['old' => 'dispatcher', 'new' => 'administrator']);
    });
});

test('LAC-11: a technician with active orders cannot leave the role (409 with the list); without them the profile is deactivated', function (): void {
    $id = (string) $this->users['technician']->getKey();
    $orders = [['id' => (string) Str::uuid7(), 'number' => 'OS-2026-000123', 'status' => 'scheduled']];
    $lifecycle = technicianLifecycle([$id => $orders]);
    app()->instance(TechnicianLifecycle::class, $lifecycle);
    $owner = SignedIn::as($this, $this->a, 'owner');

    $blocked = $owner->put("/api/v1/users/$id/role", ['role_key' => 'dispatcher']);
    $blocked->assertStatus(409)->assertJsonPath('code', 'technician_has_active_orders')->assertJsonPath('blocking_orders', $orders)->assertJsonPath('blocking_orders_total', 1);
    OpenApiContract::assertOperation($blocked, 'changeUserRole', 409);
    expect($this->a->run(fn () => CompanyUser::query()->where('user_id', $id)->value('role_key')))->toBe('technician')->and($lifecycle->deactivated)->toBe([]);

    $lifecycle2 = technicianLifecycle();
    app()->instance(TechnicianLifecycle::class, $lifecycle2);
    SignedIn::as($this, $this->a, 'owner')->put("/api/v1/users/$id/role", ['role_key' => 'dispatcher'])->assertOk();
    expect($lifecycle2->deactivated)->toBe([$id]);
});

test('AC-TEN-10-01: deactivating revokes the session at once, refuses the login, keeps the record and the remembered devices go', function (): void {
    $dispatcher = new Browser($this);
    $dispatcher->login($this->users['dispatcher']->email, SignedIn::MEMBER_PASSWORD, remember: true)->assertOk();
    $dispatcher->get('/api/v1/auth/me')->assertOk();
    $admin = SignedIn::as($this, $this->a, 'administrator');
    $id = (string) $this->users['dispatcher']->getKey();
    expect(RememberToken::query()->where('user_id', $id)->count())->toBe(1);

    $response = $admin->post("/api/v1/users/$id/deactivate");

    $response->assertOk()->assertJsonPath('data.status', 'inactive')->assertJsonPath('data.deactivated_at', fn ($value) => is_string($value));
    OpenApiContract::assertOperation($response, 'deactivateUser');
    expect(RememberToken::query()->where('user_id', $id)->count())->toBe(0);

    $revoked = $dispatcher->get('/api/v1/auth/me');
    $revoked->assertUnauthorized()->assertJsonPath('code', 'session_revoked');
    expect((new Browser($this))->login($this->users['dispatcher']->email, SignedIn::MEMBER_PASSWORD)->getStatusCode())->toBe(422);

    $this->a->run(function () use ($id): void {
        $link = CompanyUser::query()->where('user_id', $id)->sole();
        expect($link->status)->toBe('inactive')->and($link->deactivated_by)->toBe($this->users['administrator']->getKey())
            ->and(AuditLog::query()->where('event_type', 'user.deactivated')->sole()->entity_id)->toBe($id);
    });
    expect(User::query()->find($id))->not->toBeNull();
});

test('deactivating the link here leaves the links of the same account elsewhere alone', function (): void {
    $both = $this->users['technician'];
    $this->b->run(fn () => CompanyUser::query()->create(['user_id' => $both->getKey(), 'role_key' => 'technician']));
    $admin = SignedIn::as($this, $this->a, 'administrator');

    $admin->post('/api/v1/users/'.$both->getKey().'/deactivate')->assertOk();

    expect($this->b->run(fn () => CompanyUser::query()->where('user_id', $both->getKey())->value('status')))->toBe('active');
});

test('AC-TEN-10-03: the owner is protected (403 for an administrator, 409 for the owner), nobody deactivates themselves, an administrator spares a peer', function (): void {
    $admin = SignedIn::as($this, $this->a, 'administrator');
    $owner = SignedIn::as($this, $this->a, 'owner');

    $admin->post('/api/v1/users/'.$this->users['owner']->getKey().'/deactivate')->assertForbidden()->assertJsonPath('code', 'owner_protected');
    $self = $owner->post('/api/v1/users/'.$this->users['owner']->getKey().'/deactivate');
    $self->assertStatus(409)->assertJsonPath('code', 'owner_cannot_be_deactivated');
    OpenApiContract::assertOperation($self, 'deactivateUser', 409);
    $admin->post('/api/v1/users/'.$this->users['administrator']->getKey().'/deactivate')->assertStatus(409)->assertJsonPath('code', 'cannot_deactivate_self');
    $admin->post('/api/v1/users/'.$this->users['admin2']->getKey().'/deactivate')->assertForbidden()->assertJsonPath('code', 'role_hierarchy_violation');
    OpenApiContract::assertOperation($admin->post('/api/v1/users/'.$this->users['admin2']->getKey().'/deactivate'), 'deactivateUser', 403);

    expect($this->a->run(fn () => CompanyUser::query()->where('status', 'inactive')->count()))->toBe(0);
    // but the owner can deactivate an administrator
    $owner->post('/api/v1/users/'.$this->users['admin2']->getKey().'/deactivate')->assertOk();
});

test('AC-TEN-10-02: a technician with active orders cannot be deactivated (409 with the list); after the orders are reassigned it can', function (): void {
    $id = (string) $this->users['technician']->getKey();
    $orders = [
        ['id' => (string) Str::uuid7(), 'number' => 'OS-2026-000123', 'status' => 'scheduled'],
        ['id' => (string) Str::uuid7(), 'number' => 'OS-2026-000130', 'status' => 'in_progress'],
    ];
    app()->instance(TechnicianLifecycle::class, technicianLifecycle([$id => $orders]));
    $admin = SignedIn::as($this, $this->a, 'administrator');

    $blocked = $admin->post("/api/v1/users/$id/deactivate");

    $blocked->assertStatus(409)->assertJsonPath('code', 'technician_has_active_orders')->assertJsonPath('blocking_orders_total', 2)->assertJsonPath('blocking_orders.1.number', 'OS-2026-000130');
    OpenApiContract::assertOperation($blocked, 'deactivateUser', 409);
    expect($this->a->run(fn () => CompanyUser::query()->where('user_id', $id)->value('status')))->toBe('active');

    $lifecycle = technicianLifecycle();
    app()->instance(TechnicianLifecycle::class, $lifecycle);
    SignedIn::as($this, $this->a, 'administrator')->post("/api/v1/users/$id/deactivate")->assertOk();
    expect($lifecycle->deactivated)->toBe([$id]);
});

test('reactivating brings the link back without a new invitation, and the person signs in again; an active link is a 409', function (): void {
    $id = (string) $this->users['dispatcher']->getKey();
    $lifecycle = technicianLifecycle();
    app()->instance(TechnicianLifecycle::class, $lifecycle);
    $admin = SignedIn::as($this, $this->a, 'administrator');
    $admin->post("/api/v1/users/$id/deactivate")->assertOk();

    $response = $admin->post("/api/v1/users/$id/reactivate");

    $response->assertOk()->assertJsonPath('data.status', 'active')->assertJsonPath('data.deactivated_at', null);
    OpenApiContract::assertOperation($response, 'reactivateUser');
    expect((new Browser($this))->login($this->users['dispatcher']->email, SignedIn::MEMBER_PASSWORD)->getStatusCode())->toBe(200)
        ->and($lifecycle->reactivated)->toBe([$id])
        ->and($this->a->run(fn () => AuditLog::query()->where('event_type', 'user.reactivated')->count()))->toBe(1);

    $again = $admin->post("/api/v1/users/$id/reactivate");
    $again->assertStatus(409)->assertJsonPath('code', 'user_already_active');
    OpenApiContract::assertOperation($again, 'reactivateUser', 409);
});

test('every mutating route: 403 for dispatcher and technician, 404 for a member of B, 401 without a session', function (): void {
    $target = (string) $this->users['dispatcher']->getKey();
    $ofB = (string) $this->b->members['dispatcher']->getKey();
    $routes = [
        ['PUT', '/api/v1/users/%s/role', ['role_key' => 'technician']],
        ['POST', '/api/v1/users/%s/deactivate', []],
        ['POST', '/api/v1/users/%s/reactivate', []],
    ];

    foreach ($routes as [$method, $pattern, $body]) {
        foreach (['dispatcher', 'technician'] as $role) {
            SignedIn::as($this, $this->a, $role)->call($method, sprintf($pattern, $target), $body)->assertForbidden();
        }
        $notFound = SignedIn::as($this, $this->a, 'owner')->call($method, sprintf($pattern, $ofB), $body);
        $notFound->assertNotFound()->assertJsonPath('code', 'not_found');

        $anonymous = new Browser($this);
        $anonymous->csrf();
        $anonymous->call($method, sprintf($pattern, $target), $body)->assertUnauthorized();
    }

    expect($this->b->run(fn () => CompanyUser::query()->where('user_id', $ofB)->value('status')))->toBe('active')
        ->and(DB::table('company_user')->count())->toBe(0); // no tenant context left behind
});
