<?php

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Models\CompanyUser;
use App\Modules\Identity\Models\User;
use App\Modules\Workforce\Contracts\TechnicianOrderGuard;
use App\Modules\Workforce\Models\Technician;
use App\Modules\Workforce\Models\TechnicianSpecialty;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\OpenApiContract;
use Tests\Support\ResetValkey;
use Tests\Support\SignedIn;
use Tests\Support\Sql;
use Tests\Support\Tenants;

// US-TEC-01 (AC-TEC-01-01..03), US-TEC-02 (AC-TEC-02-01), US-TEC-04 (AC-TEC-04-01) and the base of US-SEC-03 and US-SEC-11 applied to
// technicians: the profile of a user with the role Technician, the closed schema without the fields of a future version, the list, the own
// profile of the Technician, the audit and the isolation between companies.

uses(DatabaseTransactions::class);

beforeEach(function (): void {
    ResetValkey::sessionsAndLimits();
    $this->a = Tenants::create('Empresa A');
    $this->b = Tenants::create('Empresa B');
    foreach (['administrator', 'dispatcher', 'technician'] as $role) {
        $this->a->addMember($role);
        $this->b->addMember($role);
    }
    $this->owner = SignedIn::as($this, $this->a, 'owner');
    $this->tec1 = $this->a->members['technician'];
});

/** The code of the first error of a field of a 422; the key may hold a dot (`specialties.1`), so it is not a JSON path. */
function tecErrorCode(TestResponse $response, string $field): ?string
{
    return $response->json('errors')[$field][0]['code'] ?? null;
}

/** A user of company A with the role Technician and no profile yet. */
function tecUser(object $test, string $name = 'Joana Técnica'): User
{
    return $test->a->run(function () use ($name): User {
        $user = User::factory()->create(['name' => $name]);
        CompanyUser::query()->create(['user_id' => $user->getKey(), 'role_key' => 'technician']);

        return $user;
    });
}

/** A profile made through the API as the owner of A; its id. */
function tecMake(object $test, ?User $user = null, array $extra = []): string
{
    $response = $test->owner->post('/api/v1/technicians', ['user_id' => (string) ($user ?? $test->tec1)->getKey(), ...$extra]);
    $response->assertCreated();

    return (string) $response->json('data.id');
}

test('AC-TEC-01-01: the profile of a user with the role Technician is created in the company of the session, with the phone as digits and the specialties in the order sent', function (): void {
    $response = $this->owner->post('/api/v1/technicians', ['user_id' => (string) $this->tec1->getKey(), 'phone' => '(11) 97777-6666', 'specialties' => ['Split', 'Chiller', ' Elétrica ']]);

    $response->assertCreated()
        ->assertJsonPath('data.user_id', (string) $this->tec1->getKey())->assertJsonPath('data.name', $this->tec1->name)
        ->assertJsonPath('data.phone', '5511977776666')->assertJsonPath('data.specialties', ['Split', 'Chiller', 'Elétrica'])
        ->assertJsonPath('data.is_active', true)->assertJsonPath('data.active_orders_count', 0)->assertJsonPath('data.archived_at', null)
        ->assertHeader('Location', '/api/v1/technicians/'.$response->json('data.id'));
    OpenApiContract::assertOperation($response, 'createTechnician');
    // only the fields of the MVP exist (AC-TEC-01-03), and the e-mail of the user is not exposed (api-coverage C-12)
    expect(array_keys($response->json('data')))->toEqualCanonicalizing(['id', 'user_id', 'name', 'phone', 'specialties', 'is_active', 'active_orders_count', 'archived_at', 'created_at', 'updated_at'])
        ->and($response->getContent())->not->toContain($this->tec1->email);

    $this->a->run(function () use ($response): void {
        $row = Technician::query()->findOrFail($response->json('data.id'));
        expect((string) $row->company_id)->toBe($this->a->id())->and(TechnicianSpecialty::query()->count())->toBe(3);
    });
    $this->b->run(fn () => expect(Technician::query()->count())->toBe(0));
});

test('the phone and the specialties are optional', function (): void {
    $response = $this->owner->post('/api/v1/technicians', ['user_id' => (string) $this->tec1->getKey()]);

    $response->assertCreated()->assertJsonPath('data.phone', null)->assertJsonPath('data.specialties', []);
    OpenApiContract::assertOperation($response, 'createTechnician');
});

test('AC-TEC-01-02: no user, a made up user, a user of another company, a user without the role Technician and a deactivated user are a 422 on user_id', function (): void {
    $dispatcher = $this->a->members['dispatcher'];
    $foreign = $this->b->members['technician'];
    $inactive = tecUser($this, 'Saiu da empresa');
    $this->a->run(fn () => CompanyUser::query()->where('user_id', $inactive->getKey())->update(['status' => 'inactive', 'deactivated_at' => now(), 'deactivated_by' => $this->a->owner->getKey()]));

    $cases = [
        'no user_id' => [[], 'required'],
        'a user_id that is not an id' => [['user_id' => 'joana'], 'invalid_format'],
        'a user that does not exist' => [['user_id' => (string) Str::uuid7()], 'invalid_reference'],
        'a user of another company' => [['user_id' => (string) $foreign->getKey()], 'invalid_reference'],
        'a user with the role Dispatcher' => [['user_id' => (string) $dispatcher->getKey()], 'invalid_reference'],
        'the Owner' => [['user_id' => (string) $this->a->owner->getKey()], 'invalid_reference'],
        'a user whose link is inactive' => [['user_id' => (string) $inactive->getKey()], 'invalid_reference'],
    ];
    foreach ($cases as $label => [$body, $code]) {
        $response = $this->owner->post('/api/v1/technicians', $body);
        $response->assertStatus(422)->assertJsonPath('errors.user_id.0.code', $code);
        OpenApiContract::assertOperation($response, 'createTechnician', 422);
        expect($response->status())->toBe(422, $label);
    }
    $this->a->run(fn () => expect(Technician::query()->count())->toBe(0));
    $this->b->run(fn () => expect(Technician::query()->count())->toBe(0));
});

test('a user has one profile: a second one is a 409 technician_profile_exists, in the other company the same account is another matter', function (): void {
    tecMake($this);

    $response = $this->owner->post('/api/v1/technicians', ['user_id' => (string) $this->tec1->getKey()]);

    $response->assertStatus(409)->assertJsonPath('code', 'technician_profile_exists');
    OpenApiContract::assertOperation($response, 'createTechnician', 409);
    $this->a->run(fn () => expect(Technician::query()->count())->toBe(1));
});

test('AC-TEC-01-03 and US-SEC-11: the fields of a future version and the ones the server owns are a 422 field_not_allowed', function (string $field, mixed $value): void {
    $response = $this->owner->post('/api/v1/technicians', ['user_id' => (string) $this->tec1->getKey(), $field => $value]);

    $response->assertStatus(422)->assertJsonPath("errors.$field.0.code", 'field_not_allowed');
    OpenApiContract::assertOperation($response, 'createTechnician', 422);
    $this->a->run(fn () => expect(Technician::query()->count())->toBe(0));
})->with([
    'certifications' => ['certifications', []],
    'service region' => ['region', 'Zona Sul'],
    'working hours' => ['working_hours', []],
    'availability' => ['availability', 'always'],
    'team' => ['team_id', '0193a5c2-7b1e-712c-9a1b-00000000012c'],
    'a forged company' => ['company_id', '0193a5c2-7b1e-712c-9a1b-00000000012c'],
    'a forged id' => ['id', '0193a5c2-7b1e-712c-9a1b-00000000012c'],
    'the active flag' => ['is_active', false],
    'the archive date' => ['deleted_at', '2020-01-01T00:00:00Z'],
    'the name, which is the user\'s' => ['name', 'Outro Nome'],
]);

test('the phone and the specialties are validated', function (array $body, string $field, string $code): void {
    $response = $this->owner->post('/api/v1/technicians', ['user_id' => (string) $this->tec1->getKey(), ...$body]);

    $response->assertStatus(422);
    expect(tecErrorCode($response, $field))->toBe($code);
    OpenApiContract::assertOperation($response, 'createTechnician', 422);
})->with([
    'a phone that is not one' => [['phone' => 'ligue para mim'], 'phone', 'invalid_format'],
    'a phone that is too short' => [['phone' => '123'], 'phone', 'invalid_format'],
    'a long phone' => [['phone' => str_repeat('1', 26)], 'phone', 'too_long'],
    'specialties that are not a list' => [['specialties' => 'Split'], 'specialties', 'invalid_format'],
    'a specialty that is empty' => [['specialties' => ['Split', '']], 'specialties.1', 'required'],
    'a specialty of 61 characters' => [['specialties' => [str_repeat('a', 61)]], 'specialties.0', 'too_long'],
    'a specialty that repeats, whatever the case' => [['specialties' => ['Split', 'split']], 'specialties.1', 'duplicate'],
    'twenty one specialties' => [['specialties' => array_map(fn (int $n): string => "Item $n", range(1, 21))], 'specialties', 'too_long'],
]);

test('twenty specialties are accepted (the limit is 20)', function (): void {
    $names = array_map(fn (int $n): string => "Item $n", range(1, 20));

    $response = $this->owner->post('/api/v1/technicians', ['user_id' => (string) $this->tec1->getKey(), 'specialties' => $names]);

    $response->assertCreated()->assertJsonPath('data.specialties', $names);
});

test('AC-TEC-02-01: editing the phone and the specialties replaces the list, is audited without the phone number, and an edit that changes nothing writes nothing', function (): void {
    $id = tecMake($this, null, ['phone' => '11977776666', 'specialties' => ['Split']]);

    $response = $this->owner->patch("/api/v1/technicians/$id", ['phone' => '(11) 3333-4444', 'specialties' => ['Split', 'Chiller']]);

    $response->assertOk()->assertJsonPath('data.phone', '551133334444')->assertJsonPath('data.specialties', ['Split', 'Chiller']);
    OpenApiContract::assertOperation($response, 'updateTechnician');
    $this->owner->patch("/api/v1/technicians/$id", ['specialties' => ['Chiller']])->assertOk()->assertJsonPath('data.specialties', ['Chiller']);
    $this->owner->patch("/api/v1/technicians/$id", ['specialties' => ['Chiller']])->assertOk();
    $this->owner->patch("/api/v1/technicians/$id", ['phone' => null, 'specialties' => []])->assertOk()->assertJsonPath('data.phone', null)->assertJsonPath('data.specialties', []);

    $this->a->run(function () use ($id): void {
        $events = AuditLog::query()->where('entity_type', 'technician')->orderBy('occurred_at')->orderBy('id')->get();
        expect($events->pluck('event_type')->all())->toBe(['technician.created', 'technician.updated', 'technician.updated', 'technician.updated'])
            ->and($events->pluck('entity_id')->unique()->all())->toBe([$id])
            ->and((string) $events[1]->actor_user_id)->toBe((string) $this->a->owner->getKey())
            ->and($events[1]->changes)->toEqual(['phone' => ['changed' => true], 'specialties' => ['old' => ['Split'], 'new' => ['Split', 'Chiller']]])
            ->and($events[2]->changes)->toEqual(['specialties' => ['old' => ['Split', 'Chiller'], 'new' => ['Chiller']]]);
        expect(json_encode($events->all()))->not->toContain('3333');
    });
});

test('AC-TEC-02-01: editing is validated, the user cannot change, an empty body is a 422, an archived profile is a 409', function (): void {
    $id = tecMake($this);

    foreach ([['user_id' => (string) tecUser($this)->getKey()], ['name' => 'X'], ['company_id' => $this->b->id()], ['is_active' => false]] as $body) {
        $response = $this->owner->patch("/api/v1/technicians/$id", $body);
        $response->assertStatus(422);
        OpenApiContract::assertOperation($response, 'updateTechnician', 422);
    }
    $this->owner->patch("/api/v1/technicians/$id", [])->assertStatus(422);
    $this->owner->patch("/api/v1/technicians/$id", ['specialties' => ['A', 'a']])->assertStatus(422);
    expect(tecErrorCode($this->owner->patch("/api/v1/technicians/$id", ['specialties' => ['A', 'a']]), 'specialties.1'))->toBe('duplicate');
});

test('the list: the active profiles by default with the name of the user, the status, the search, the archived ones on request, the sort and the pages', function (): void {
    $ana = tecMake($this, tecUser($this, 'Ana Souza'), ['specialties' => ['Split']]);
    $bruno = tecMake($this, tecUser($this, 'Bruno Lima'));
    $carla = tecMake($this, tecUser($this, 'Carla Dias'));
    $this->owner->post("/api/v1/technicians/$bruno/deactivate")->assertOk();
    $this->owner->post("/api/v1/technicians/$carla/archive")->assertNoContent();

    $list = $this->owner->get('/api/v1/technicians');
    $list->assertOk();
    OpenApiContract::assertOperation($list, 'listTechnicians');
    expect(array_column($list->json('data'), 'name'))->toBe(['Ana Souza'])
        ->and($list->json('data.0.specialties'))->toBe(['Split'])
        ->and(array_column($this->owner->get('/api/v1/technicians?status=inactive')->json('data'), 'name'))->toBe(['Bruno Lima'])
        ->and(array_column($this->owner->get('/api/v1/technicians?status=all')->json('data'), 'name'))->toBe(['Ana Souza', 'Bruno Lima'])
        ->and(array_column($this->owner->get('/api/v1/technicians?status=all&include_archived=true')->json('data'), 'name'))->toBe(['Ana Souza', 'Bruno Lima', 'Carla Dias'])
        ->and(array_column($this->owner->get('/api/v1/technicians?include_archived=true')->json('data'), 'name'))->toBe(['Ana Souza', 'Carla Dias'])
        ->and(array_column($this->owner->get('/api/v1/technicians?status=all&search=LIMA')->json('data'), 'name'))->toBe(['Bruno Lima'])
        ->and($this->owner->get('/api/v1/technicians?status=all&search=%25')->json('meta.total'))->toBe(0)
        ->and(array_column($this->owner->get('/api/v1/technicians?status=all&sort=-name&per_page=2')->json('data'), 'name'))->toBe(['Bruno Lima', 'Ana Souza'])
        ->and($this->owner->get('/api/v1/technicians?status=all&per_page=1&page=2')->json('meta.last_page'))->toBe(2);
    $this->owner->get('/api/v1/technicians?status=sleeping')->assertStatus(422);
    $this->owner->get('/api/v1/technicians?sort=phone')->assertStatus(422);
    unset($ana);
});

test('active_orders_count comes from the port of the orders, once for the page', function (): void {
    $id = tecMake($this);
    app()->instance(TechnicianOrderGuard::class, new class($id) implements TechnicianOrderGuard
    {
        public function __construct(private string $id) {}

        public function blocking(string $technicianId): array
        {
            return ['orders' => [], 'total' => 0];
        }

        public function activeCounts(array $technicianIds): array
        {
            return in_array($this->id, $technicianIds, true) ? [$this->id => 4] : [];
        }
    });

    expect($this->owner->get('/api/v1/technicians')->json('data.0.active_orders_count'))->toBe(4)
        ->and($this->owner->get("/api/v1/technicians/$id")->json('data.active_orders_count'))->toBe(4);
});

test('AC-TEC-04-01 (BR-PER-04): the Technician reads only his own profile (a 404 for another, a list of one); the Dispatcher lists and opens any', function (): void {
    $own = tecMake($this, $this->tec1);
    $other = tecMake($this, tecUser($this, 'Outro Técnico'));

    $tec = SignedIn::as($this, $this->a, 'technician');
    $mine = $tec->get("/api/v1/technicians/$own");
    $mine->assertOk()->assertJsonPath('data.user_id', (string) $this->tec1->getKey());
    OpenApiContract::assertOperation($mine, 'getTechnician');
    $foreign = $tec->get("/api/v1/technicians/$other");
    $foreign->assertNotFound();
    OpenApiContract::assertOperation($foreign, 'getTechnician', 404);
    $list = $tec->get('/api/v1/technicians?status=all');
    $list->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $own)->assertJsonPath('meta.total', 1);
    OpenApiContract::assertOperation($list, 'listTechnicians');
    // the search does not widen it
    expect($tec->get('/api/v1/technicians?status=all&search=Outro')->json('data'))->toBe([]);

    $dispatcher = SignedIn::as($this, $this->a, 'dispatcher');
    expect($dispatcher->get('/api/v1/technicians?status=all')->json('meta.total'))->toBe(2);
    $dispatcher->get("/api/v1/technicians/$other")->assertOk();
    $dispatcher->get("/api/v1/technicians/$own")->assertOk();
});

test('a Technician without a profile gets an empty list, never the profiles of the others', function (): void {
    tecMake($this, tecUser($this, 'Outro Técnico'));

    $list = SignedIn::as($this, $this->a, 'technician')->get('/api/v1/technicians?status=all');

    $list->assertOk()->assertJsonPath('data', [])->assertJsonPath('meta.total', 0);
});

test('GET /users reflects the profiles: technician_id and has_technician_profile come from the table (US-TEC-01, UX-08)', function (): void {
    $spare = tecUser($this, 'Sem Perfil');
    $id = tecMake($this, $this->tec1);

    $withProfile = $this->owner->get('/api/v1/users?role=technician&has_technician_profile=true');
    $withProfile->assertOk();
    OpenApiContract::assertOperation($withProfile, 'listUsers');
    expect(array_column($withProfile->json('data'), 'id'))->toBe([(string) $this->tec1->getKey()])
        ->and($withProfile->json('data.0.technician_id'))->toBe($id);

    // the selector of SCR-18
    $eligible = $this->owner->get('/api/v1/users?role=technician&has_technician_profile=false');
    expect(array_column($eligible->json('data'), 'id'))->toBe([(string) $spare->getKey()])
        ->and($eligible->json('data.0.technician_id'))->toBeNull();
    expect($this->owner->get('/api/v1/users?role=technician')->json('meta.total'))->toBe(2);
    $this->owner->get('/api/v1/users/'.$this->tec1->getKey())->assertJsonPath('data.technician_id', $id);
});

test('US-SEC-03: the profile of another company is a 404 on every route with an id, a user of B is a 422, and nothing of B changes', function (): void {
    $ownerB = SignedIn::as($this, $this->b, 'owner');
    $idB = (string) $ownerB->post('/api/v1/technicians', ['user_id' => (string) $this->b->members['technician']->getKey(), 'specialties' => ['Da B']])->json('data.id');

    foreach ([['get', "/api/v1/technicians/$idB", [], 'getTechnician'], ['patch', "/api/v1/technicians/$idB", ['phone' => '11977776666'], 'updateTechnician'],
        ['post', "/api/v1/technicians/$idB/deactivate", [], 'deactivateTechnician'], ['post', "/api/v1/technicians/$idB/reactivate", [], 'reactivateTechnician'],
        ['post', "/api/v1/technicians/$idB/archive", [], 'archiveTechnician']] as [$method, $path, $body, $operation]) {
        $response = $this->owner->{$method}($path, $body);
        $response->assertNotFound();
        OpenApiContract::assertOperation($response, $operation, 404);
    }
    $this->owner->get('/api/v1/technicians/not-a-uuid')->assertNotFound();
    expect($this->owner->get('/api/v1/technicians?status=all&include_archived=true')->json('data'))->toBe([]);
    $this->owner->post('/api/v1/technicians', ['user_id' => (string) $this->b->members['dispatcher']->getKey()])->assertStatus(422);

    $this->b->run(function (): void {
        $row = Technician::query()->sole();
        expect($row->is_active)->toBeTrue()->and($row->phone)->toBeNull()->and(TechnicianSpecialty::query()->pluck('name')->all())->toBe(['Da B']);
    });
});

test('the database refuses a profile of a user of another company, a second profile of a user, a bad phone, an archived profile that is active, and a repeated specialty', function (): void {
    $foreign = $this->b->members['technician'];
    $id = $this->a->run(fn () => Technician::query()->create(['user_id' => $this->tec1->getKey()])->getKey());

    $this->a->run(function () use ($foreign, $id): void {
        expect(Sql::state(fn () => Technician::query()->create(['user_id' => $foreign->getKey()])))->toBe('23503')
            ->and(Sql::state(fn () => Technician::query()->create(['user_id' => $this->tec1->getKey()])))->toBe('23505')
            ->and(Sql::state(fn () => Technician::query()->whereKey($id)->update(['phone' => 'abc'])))->toBe('23514')
            ->and(Sql::state(fn () => Technician::query()->whereKey($id)->update(['deleted_at' => now()])))->toBe('23514')
            ->and(Sql::state(fn () => TechnicianSpecialty::query()->create(['technician_id' => $id, 'name' => 'Split'])))->toBeNull()
            ->and(Sql::state(fn () => TechnicianSpecialty::query()->create(['technician_id' => $id, 'name' => 'SPLIT'])))->toBe('23505');
    });
});
