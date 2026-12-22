<?php

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Models\CompanyUser;
use App\Modules\Identity\Models\User;
use App\Modules\Workforce\Contracts\TechnicianOrderGuard;
use App\Modules\Workforce\Models\Technician;
use App\Modules\Workforce\Support\NoTechnicianOrders;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\Support\Browser;
use Tests\Support\OpenApiContract;
use Tests\Support\ResetValkey;
use Tests\Support\SignedIn;
use Tests\Support\Tenants;

// US-TEC-03 (AC-TEC-03-01, 02), US-TEN-10 for the technician (the same action as on the user), BR-TEC-03 and BR-USR-06: deactivating,
// reactivating and archiving a profile, the 409 with the list of orders (through the port), the sessions
// that end, the coherence with `POST /users/{id}/deactivate`, and the audit.

uses(DatabaseTransactions::class);

beforeEach(function (): void {
    ResetValkey::sessionsAndLimits();
    $this->a = Tenants::create('Empresa A');
    foreach (['administrator', 'dispatcher', 'technician'] as $role) {
        $this->a->addMember($role);
    }
    $this->owner = SignedIn::as($this, $this->a, 'owner');
    $this->tec1 = $this->a->members['technician'];
    $this->profile = (string) $this->owner->post('/api/v1/technicians', ['user_id' => (string) $this->tec1->getKey(), 'phone' => '11977776666', 'specialties' => ['Split']])->json('data.id');
});

/** A port that says the technician has the given orders (what the orders will answer from `work_orders`). */
function tecOrders(string $technicianId, array $orders): void
{
    app()->instance(TechnicianOrderGuard::class, new class($technicianId, $orders) implements TechnicianOrderGuard
    {
        public function __construct(private string $id, private array $orders) {}

        public function blocking(string $technicianId): array
        {
            return $technicianId === $this->id ? ['orders' => $this->orders, 'total' => count($this->orders)] : ['orders' => [], 'total' => 0];
        }

        public function activeCounts(array $technicianIds): array
        {
            return in_array($this->id, $technicianIds, true) ? [$this->id => count($this->orders)] : [];
        }
    });
}

function tecLink(object $test, User $user): CompanyUser
{
    return $test->a->run(fn () => CompanyUser::query()->where('user_id', $user->getKey())->sole());
}

test('AC-TEC-03-01: with an active order the deactivation is a 409 with the list; after the orders are gone it is a 200 and the technician loses the login', function (): void {
    $browser = new Browser($this);
    $browser->login($this->tec1->email, SignedIn::MEMBER_PASSWORD)->assertOk();
    $orders = [['id' => (string) Str::uuid7(), 'number' => 'OS-2026-000123', 'status' => 'scheduled']];
    tecOrders($this->profile, $orders);

    $blocked = $this->owner->post("/api/v1/technicians/{$this->profile}/deactivate");

    $blocked->assertStatus(409)->assertJsonPath('code', 'technician_has_active_orders')->assertJsonPath('blocking_orders_total', 1)
        ->assertJsonPath('blocking_orders.0.number', 'OS-2026-000123')->assertJsonPath('blocking_orders.0.status', 'scheduled');
    OpenApiContract::assertOperation($blocked, 'deactivateTechnician', 409);
    $browser->get('/api/v1/auth/me')->assertOk();
    $this->a->run(fn () => expect(Technician::query()->whereKey($this->profile)->value('is_active'))->toBeTrue());
    expect(tecLink($this, $this->tec1)->status)->toBe('active');

    // the same orders block the archive and the deactivation of the user, with the same list
    $this->owner->post("/api/v1/technicians/{$this->profile}/archive")->assertStatus(409)->assertJsonPath('blocking_orders_total', 1);
    $this->owner->post("/api/v1/users/{$this->tec1->getKey()}/deactivate")->assertStatus(409)->assertJsonPath('code', 'technician_has_active_orders');

    app()->instance(TechnicianOrderGuard::class, new NoTechnicianOrders);
    $ok = $this->owner->post("/api/v1/technicians/{$this->profile}/deactivate");
    $ok->assertOk()->assertJsonPath('data.is_active', false)->assertJsonPath('data.archived_at', null);
    OpenApiContract::assertOperation($ok, 'deactivateTechnician');

    expect(tecLink($this, $this->tec1)->status)->toBe('inactive');
    $browser->get('/api/v1/auth/me')->assertUnauthorized()->assertJsonPath('code', 'session_revoked');
    expect((new Browser($this))->login($this->tec1->email, SignedIn::MEMBER_PASSWORD)->getStatusCode())->toBe(422);

    $this->a->run(function (): void {
        $events = AuditLog::query()->whereIn('event_type', ['technician.deactivated', 'user.deactivated'])->get()->keyBy('event_type');
        expect($events->keys()->all())->toEqualCanonicalizing(['technician.deactivated', 'user.deactivated'])
            ->and((string) $events['technician.deactivated']->entity_id)->toBe($this->profile)
            ->and((string) $events['user.deactivated']->entity_id)->toBe((string) $this->tec1->getKey())
            ->and((string) $events['technician.deactivated']->actor_user_id)->toBe((string) $this->a->owner->getKey());
    });
});

test('the profile stays in the list of inactive ones, with its data; deactivating again is a 409', function (): void {
    $this->owner->post("/api/v1/technicians/{$this->profile}/deactivate")->assertOk();

    $again = $this->owner->post("/api/v1/technicians/{$this->profile}/deactivate");
    $again->assertStatus(409)->assertJsonPath('code', 'technician_already_inactive');
    OpenApiContract::assertOperation($again, 'deactivateTechnician', 409);

    expect($this->owner->get('/api/v1/technicians')->json('data'))->toBe([]);
    $inactive = $this->owner->get('/api/v1/technicians?status=inactive');
    expect($inactive->json('data.0.phone'))->toBe('5511977776666')->and($inactive->json('data.0.specialties'))->toBe(['Split'])->and($inactive->json('data.0.is_active'))->toBeFalse();
    // an inactive profile can still be edited (only an archived one cannot)
    $this->owner->patch("/api/v1/technicians/{$this->profile}", ['specialties' => ['Split', 'Chiller']])->assertOk();
});

test('reactivating brings back the profile and the login; a profile that is active is a 409', function (): void {
    $active = $this->owner->post("/api/v1/technicians/{$this->profile}/reactivate");
    $active->assertStatus(409)->assertJsonPath('code', 'technician_already_active');
    OpenApiContract::assertOperation($active, 'reactivateTechnician', 409);

    $this->owner->post("/api/v1/technicians/{$this->profile}/deactivate")->assertOk();
    $back = $this->owner->post("/api/v1/technicians/{$this->profile}/reactivate");

    $back->assertOk()->assertJsonPath('data.is_active', true);
    OpenApiContract::assertOperation($back, 'reactivateTechnician');
    expect(tecLink($this, $this->tec1)->status)->toBe('active');
    (new Browser($this))->login($this->tec1->email, SignedIn::MEMBER_PASSWORD)->assertOk();
    $this->a->run(fn () => expect(AuditLog::query()->where('event_type', 'user.reactivated')->count())->toBe(1));
});

test('coherence with the user: deactivating the user deactivates the profile, reactivating the user reactivates it, and the other way round', function (): void {
    $userId = (string) $this->tec1->getKey();

    $this->owner->post("/api/v1/users/$userId/deactivate")->assertOk();
    $this->a->run(fn () => expect(Technician::query()->whereKey($this->profile)->value('is_active'))->toBeFalse());
    expect($this->owner->get('/api/v1/technicians?status=inactive')->json('data.0.id'))->toBe($this->profile);

    $this->owner->post("/api/v1/users/$userId/reactivate")->assertOk();
    $this->a->run(fn () => expect(Technician::query()->whereKey($this->profile)->value('is_active'))->toBeTrue());

    // through the profile, then the user is told it is inactive already
    $this->owner->post("/api/v1/technicians/{$this->profile}/deactivate")->assertOk();
    $this->owner->post("/api/v1/users/$userId/deactivate")->assertOk()->assertJsonPath('data.status', 'inactive');
    $this->owner->post("/api/v1/users/$userId/reactivate")->assertOk();
    $this->a->run(fn () => expect(Technician::query()->whereKey($this->profile)->value('is_active'))->toBeTrue());
});

test('the role of a technician cannot leave Technician with active orders (409); without them the profile is deactivated with the role change', function (): void {
    $userId = (string) $this->tec1->getKey();
    tecOrders($this->profile, [['id' => (string) Str::uuid7(), 'number' => 'OS-2026-000200', 'status' => 'waiting']]);
    $this->owner->put("/api/v1/users/$userId/role", ['role_key' => 'dispatcher'])->assertStatus(409)->assertJsonPath('code', 'technician_has_active_orders');

    app()->instance(TechnicianOrderGuard::class, new NoTechnicianOrders);
    $this->owner->put("/api/v1/users/$userId/role", ['role_key' => 'dispatcher'])->assertOk();

    $this->a->run(fn () => expect(Technician::query()->whereKey($this->profile)->value('is_active'))->toBeFalse());
    // the user is a Dispatcher now: the profile does not come back by itself, and the technician list is not about him
    expect($this->owner->get('/api/v1/technicians')->json('data'))->toBe([]);
});

test('US-TEC-03: archiving implies deactivating, is a 204, keeps the row and the history, ends the login, and the profile cannot be edited, reactivated or archived again', function (): void {
    $browser = new Browser($this);
    $browser->login($this->tec1->email, SignedIn::MEMBER_PASSWORD)->assertOk();

    $archive = $this->owner->post("/api/v1/technicians/{$this->profile}/archive");
    $archive->assertNoContent();
    OpenApiContract::assertOperation($archive, 'archiveTechnician', 204);

    $this->a->run(function (): void {
        $row = Technician::withTrashed()->findOrFail($this->profile);
        expect($row->deleted_at)->not->toBeNull()->and($row->is_active)->toBeFalse();
        expect(AuditLog::query()->whereIn('event_type', ['technician.archived', 'technician.deactivated', 'user.deactivated'])->pluck('event_type')->all())
            ->toEqualCanonicalizing(['technician.archived', 'technician.deactivated', 'user.deactivated']);
    });
    $browser->get('/api/v1/auth/me')->assertUnauthorized();
    expect($this->owner->get('/api/v1/technicians?status=all')->json('data'))->toBe([]);

    $read = $this->owner->get("/api/v1/technicians/{$this->profile}");
    $read->assertOk()->assertJsonPath('data.archived_at', fn ($value) => is_string($value))->assertJsonPath('data.is_active', false);
    OpenApiContract::assertOperation($read, 'getTechnician');

    foreach ([['patch', ['phone' => '11999990000'], 'updateTechnician'], ['post', [], 'deactivateTechnician'], ['post', [], 'reactivateTechnician'], ['post', [], 'archiveTechnician']] as [$method, $body, $operation]) {
        $path = "/api/v1/technicians/{$this->profile}".match ($operation) {
            'updateTechnician' => '', 'deactivateTechnician' => '/deactivate', 'reactivateTechnician' => '/reactivate', default => '/archive',
        };
        $response = $this->owner->{$method}($path, $body);
        $response->assertStatus(409)->assertJsonPath('code', 'technician_archived');
        OpenApiContract::assertOperation($response, $operation, 409);
    }

    // one profile per user, even an archived one: no new profile for the same user
    $this->owner->post('/api/v1/technicians', ['user_id' => (string) $this->tec1->getKey()])->assertStatus(409)->assertJsonPath('code', 'technician_profile_exists');
    expect($this->owner->get('/api/v1/users?role=technician&has_technician_profile=false&status=all')->json('data'))->toBe([]);
});

test('archiving a profile whose user was deactivated before works, and writes the archive event once', function (): void {
    $this->owner->post("/api/v1/users/{$this->tec1->getKey()}/deactivate")->assertOk();

    $this->owner->post("/api/v1/technicians/{$this->profile}/archive")->assertNoContent();

    $this->a->run(fn () => expect(AuditLog::query()->where('event_type', 'technician.archived')->count())->toBe(1)->and(AuditLog::query()->where('event_type', 'user.deactivated')->count())->toBe(1));
});

test('the Administrator may deactivate and archive a technician; the Dispatcher and the Technician may not (403)', function (): void {
    $admin = SignedIn::as($this, $this->a, 'administrator');
    $admin->post("/api/v1/technicians/{$this->profile}/deactivate")->assertOk();
    $admin->post("/api/v1/technicians/{$this->profile}/reactivate")->assertOk();

    foreach (['dispatcher', 'technician'] as $role) {
        $browser = SignedIn::as($this, $this->a, $role);
        foreach (['deactivate', 'reactivate', 'archive'] as $action) {
            $browser->post("/api/v1/technicians/{$this->profile}/$action")->assertForbidden();
        }
        $browser->patch("/api/v1/technicians/{$this->profile}", ['phone' => '11999990000'])->assertForbidden();
    }
    $this->a->run(fn () => expect(Technician::query()->whereKey($this->profile)->value('is_active'))->toBeTrue());
});

test('AC-TEC-03-02: an inactive profile is the one the selector of the orders will not offer: it is out of the default list', function (): void {
    $other = (string) $this->owner->post('/api/v1/technicians', ['user_id' => (string) $this->a->members['dispatcher']->getKey()])->getStatusCode();
    expect($other)->toBe('422');

    $this->owner->post("/api/v1/technicians/{$this->profile}/deactivate")->assertOk();
    expect($this->owner->get('/api/v1/technicians')->json('data'))->toBe([]);
    // The 422 of assigning an order to an inactive technician (BR-WO-20) is in the work order tests: here the profile is not in the active list
});
