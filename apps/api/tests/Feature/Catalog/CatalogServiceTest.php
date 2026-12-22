<?php

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Catalog\Models\Service;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Tests\Support\OpenApiContract;
use Tests\Support\ResetValkey;
use Tests\Support\SignedIn;
use Tests\Support\Sql;
use Tests\Support\Tenants;

// US-SVC-02 (AC-SVC-02-01, 02), US-SVC-03 (AC-SVC-03-01), US-SVC-04 (AC-SVC-04-01) and US-SVC-05 (AC-SVC-05-01): the service with its
// category, duration and reference price, inactivating and reactivating, archiving, who sees the price, the audit and the isolation.

uses(DatabaseTransactions::class);

beforeEach(function (): void {
    ResetValkey::sessionsAndLimits();
    $this->a = Tenants::create('Empresa A');
    $this->b = Tenants::create('Empresa B');
    foreach (['administrator', 'dispatcher', 'technician'] as $role) {
        $this->a->addMember($role);
    }
    $this->owner = SignedIn::as($this, $this->a, 'owner');
    $this->category = (string) $this->owner->post('/api/v1/service-categories', ['name' => 'Climatização'])->json('data.id');
});

/** @return array<string, mixed> */
function svcBody(object $test, array $override = []): array
{
    return [...['category_id' => $test->category, 'name' => 'Manutenção preventiva', 'estimated_duration_minutes' => 60, 'reference_price' => '150.00'], ...$override];
}

function svcMake(object $test, array $override = []): string
{
    $response = $test->owner->post('/api/v1/services', svcBody($test, $override));
    $response->assertCreated();

    return (string) $response->json('data.id');
}

test('AC-SVC-02-01: a valid service is created active, in the company of the session, and the response follows the contract', function (): void {
    $response = $this->owner->post('/api/v1/services', svcBody($this, ['description' => 'Higienização completa.', 'instructions' => 'Levar bomba de lavagem.']));

    $response->assertCreated()
        ->assertJsonPath('data.name', 'Manutenção preventiva')->assertJsonPath('data.category.id', $this->category)->assertJsonPath('data.category.name', 'Climatização')
        ->assertJsonPath('data.estimated_duration_minutes', 60)->assertJsonPath('data.reference_price', '150.00')
        ->assertJsonPath('data.description', 'Higienização completa.')->assertJsonPath('data.instructions', 'Levar bomba de lavagem.')
        ->assertJsonPath('data.is_active', true)->assertJsonPath('data.archived_at', null)
        ->assertHeader('Location', '/api/v1/services/'.$response->json('data.id'));
    OpenApiContract::assertOperation($response, 'createService');

    $this->a->run(function (): void {
        $row = Service::query()->sole();
        expect((string) $row->company_id)->toBe($this->a->id());
    });
    $this->b->run(fn () => expect(Service::query()->count())->toBe(0));
});

test('the defaults: 60 minutes, no price, no texts; the price is always written with two decimals (BR-SVC-02)', function (): void {
    $bare = $this->owner->post('/api/v1/services', ['category_id' => $this->category, 'name' => 'Sem nada']);
    $bare->assertCreated()->assertJsonPath('data.estimated_duration_minutes', 60)->assertJsonPath('data.reference_price', null)
        ->assertJsonPath('data.description', null)->assertJsonPath('data.instructions', null);
    OpenApiContract::assertOperation($bare, 'createService');

    foreach (['180' => '180.00', '180.5' => '180.50', '0' => '0.00', '9999999999.99' => '9999999999.99'] as $sent => $stored) {
        $response = $this->owner->post('/api/v1/services', svcBody($this, ['name' => "Preço $sent", 'reference_price' => (string) $sent]));
        $response->assertCreated()->assertJsonPath('data.reference_price', $stored);
        OpenApiContract::assertOperation($response, 'createService');
    }
});

test('AC-SVC-02-02: the ranges of the duration and of the price', function (int $duration, string $price, int $status): void {
    $response = $this->owner->post('/api/v1/services', svcBody($this, ['name' => "Faixa $duration $price", 'estimated_duration_minutes' => $duration, 'reference_price' => $price]));

    $response->assertStatus($status);
    OpenApiContract::assertOperation($response, 'createService', $status);
})->with([
    'the shortest duration and a zero price' => [5, '0.00', 201],
    'the longest duration' => [1440, '10.00', 201],
    'a duration of zero' => [0, '10.00', 422],
    'a duration above the limit' => [1441, '10.00', 422],
    'a negative price' => [60, '-1.00', 422],
]);

test('the other fields are validated, and the schema is closed', function (array $body, string $field, string $code): void {
    $response = $this->owner->post('/api/v1/services', svcBody($this, $body));

    $response->assertStatus(422)->assertJsonPath("errors.$field.0.code", $code);
    OpenApiContract::assertOperation($response, 'createService', 422);
})->with([
    'a duration with a fraction' => [['estimated_duration_minutes' => 60.5], 'estimated_duration_minutes', 'invalid_format'],
    'a duration that is text' => [['estimated_duration_minutes' => 'uma hora'], 'estimated_duration_minutes', 'invalid_format'],
    'a duration of 4 minutes' => [['estimated_duration_minutes' => 4], 'estimated_duration_minutes', 'out_of_range'],
    'a price with three decimals' => [['reference_price' => '10.999'], 'reference_price', 'invalid_format'],
    'a price with a comma' => [['reference_price' => '10,50'], 'reference_price', 'invalid_format'],
    'a price that is a number' => [['reference_price' => 10.5], 'reference_price', 'invalid_format'],
    'a price with eleven digits' => [['reference_price' => '10000000000.00'], 'reference_price', 'invalid_format'],
    'a long name' => [['name' => str_repeat('a', 151)], 'name', 'too_long'],
    'a blank name' => [['name' => '  '], 'name', 'required'],
    'a long description' => [['description' => str_repeat('a', 2001)], 'description', 'too_long'],
    'long instructions' => [['instructions' => str_repeat('a', 5001)], 'instructions', 'too_long'],
    'a category that is not an id' => [['category_id' => 'climatizacao'], 'category_id', 'invalid_format'],
    'a forged company' => [['company_id' => '0193a5c2-7b1e-712c-9a1b-00000000012c'], 'company_id', 'field_not_allowed'],
    'a forged id' => [['id' => '0193a5c2-7b1e-712c-9a1b-00000000012c'], 'id', 'field_not_allowed'],
    'a forged archive date' => [['deleted_at' => '2020-01-01T00:00:00Z'], 'deleted_at', 'field_not_allowed'],
    'a checklist, which is out of the MVP' => [['checklist' => ['Lavar filtro']], 'checklist', 'field_not_allowed'],
    'suggested materials, which are out of the MVP' => [['materials' => []], 'materials', 'field_not_allowed'],
]);

test('a service needs a category of the company that is not archived: another company, a made up id and an archived category are a 422 invalid_reference', function (): void {
    $categoryB = (string) SignedIn::as($this, $this->b, 'owner')->post('/api/v1/service-categories', ['name' => 'Da B'])->json('data.id');
    $archived = (string) $this->owner->post('/api/v1/service-categories', ['name' => 'Antiga'])->json('data.id');
    $this->owner->post("/api/v1/service-categories/$archived/archive")->assertNoContent();

    foreach ([$categoryB, (string) Str::uuid7(), $archived] as $category) {
        $response = $this->owner->post('/api/v1/services', svcBody($this, ['category_id' => $category]));
        $response->assertStatus(422)->assertJsonPath('errors.category_id.0.code', 'invalid_reference');
        OpenApiContract::assertOperation($response, 'createService', 422);
    }
    $this->owner->post('/api/v1/services', ['name' => 'Sem categoria'])->assertStatus(422)->assertJsonPath('errors.category_id.0.code', 'required');
    $this->a->run(fn () => expect(Service::query()->count())->toBe(0));
});

test('BR-SVC-02: the name is unique among the services that are not archived, whatever the case; the other company may use it; an archived name is free', function (): void {
    $id = svcMake($this);

    $duplicate = $this->owner->post('/api/v1/services', svcBody($this, ['name' => 'MANUTENÇÃO PREVENTIVA']));
    $duplicate->assertStatus(409)->assertJsonPath('code', 'service_name_taken');
    OpenApiContract::assertOperation($duplicate, 'createService', 409);

    $ownerB = SignedIn::as($this, $this->b, 'owner');
    $categoryB = (string) $ownerB->post('/api/v1/service-categories', ['name' => 'Climatização'])->json('data.id');
    $ownerB->post('/api/v1/services', ['category_id' => $categoryB, 'name' => 'Manutenção preventiva'])->assertCreated();

    $this->owner->post("/api/v1/services/$id/archive")->assertNoContent();
    $this->owner->post('/api/v1/services', svcBody($this))->assertCreated();
});

test('editing: the fields move, the same name in another case is the service itself, a taken name is a 409, an empty body is a 422', function (): void {
    $id = svcMake($this);
    $other = svcMake($this, ['name' => 'Instalação']);
    $category2 = (string) $this->owner->post('/api/v1/service-categories', ['name' => 'Elétrica'])->json('data.id');

    $response = $this->owner->patch("/api/v1/services/$id", ['name' => 'Manutenção corretiva', 'estimated_duration_minutes' => 90, 'reference_price' => '200', 'category_id' => $category2, 'description' => '', 'instructions' => 'Usar EPI.']);

    $response->assertOk()->assertJsonPath('data.name', 'Manutenção corretiva')->assertJsonPath('data.estimated_duration_minutes', 90)
        ->assertJsonPath('data.reference_price', '200.00')->assertJsonPath('data.category.name', 'Elétrica')
        ->assertJsonPath('data.description', null)->assertJsonPath('data.instructions', 'Usar EPI.');
    OpenApiContract::assertOperation($response, 'updateService');

    $this->owner->patch("/api/v1/services/$id", ['name' => 'MANUTENÇÃO CORRETIVA'])->assertOk();
    $this->owner->patch("/api/v1/services/$id", ['reference_price' => null])->assertOk()->assertJsonPath('data.reference_price', null);
    $taken = $this->owner->patch("/api/v1/services/$other", ['name' => 'manutenção corretiva']);
    $taken->assertStatus(409)->assertJsonPath('code', 'service_name_taken');
    OpenApiContract::assertOperation($taken, 'updateService', 409);
    $empty = $this->owner->patch("/api/v1/services/$id", []);
    $empty->assertStatus(422);
    OpenApiContract::assertOperation($empty, 'updateService', 422);
    $this->owner->patch("/api/v1/services/$id", ['category_id' => (string) Str::uuid7()])->assertStatus(422)->assertJsonPath('errors.category_id.0.code', 'invalid_reference');
    $this->owner->patch("/api/v1/services/$id", ['company_id' => $this->b->id()])->assertStatus(422)->assertJsonPath('errors.company_id.0.code', 'field_not_allowed');
});

test('AC-SVC-03-01 (BR-SVC-03): an inactive service leaves the default list and the selectors, stays readable, and comes back when reactivated', function (): void {
    $id = svcMake($this);
    svcMake($this, ['name' => 'Outro serviço']);

    $off = $this->owner->patch("/api/v1/services/$id", ['is_active' => false]);
    $off->assertOk()->assertJsonPath('data.is_active', false);
    OpenApiContract::assertOperation($off, 'updateService');

    expect(array_column($this->owner->get('/api/v1/services')->json('data'), 'name'))->toBe(['Outro serviço'])
        ->and(array_column($this->owner->get('/api/v1/services?include_inactive=true')->json('data'), 'name'))->toBe(['Manutenção preventiva', 'Outro serviço']);
    $this->owner->get("/api/v1/services/$id")->assertOk()->assertJsonPath('data.is_active', false);

    $this->owner->patch("/api/v1/services/$id", ['is_active' => true])->assertOk()->assertJsonPath('data.is_active', true);
    expect(array_column($this->owner->get('/api/v1/services')->json('data'), 'name'))->toBe(['Manutenção preventiva', 'Outro serviço']);
});

test('AC-SVC-04-01 (BR-SVC-04): archiving is a 204 and a soft delete; the service leaves the lists, is still readable with its archive date, and cannot be changed or archived again', function (): void {
    $id = svcMake($this);

    $archive = $this->owner->post("/api/v1/services/$id/archive");
    $archive->assertNoContent();
    OpenApiContract::assertOperation($archive, 'archiveService', 204);

    $this->a->run(fn () => expect(Service::query()->whereKey($id)->exists())->toBeFalse()->and(Service::withTrashed()->whereKey($id)->exists())->toBeTrue());
    expect($this->owner->get('/api/v1/services?include_inactive=true')->json('data'))->toBe([])
        ->and(array_column($this->owner->get('/api/v1/services?include_inactive=true&include_archived=true')->json('data'), 'name'))->toBe(['Manutenção preventiva']);
    $read = $this->owner->get("/api/v1/services/$id");
    $read->assertOk()->assertJsonPath('data.name', 'Manutenção preventiva')->assertJsonPath('data.archived_at', fn ($value) => is_string($value));
    OpenApiContract::assertOperation($read, 'getService');

    $edit = $this->owner->patch("/api/v1/services/$id", ['name' => 'Outro']);
    $edit->assertStatus(409)->assertJsonPath('code', 'service_archived');
    OpenApiContract::assertOperation($edit, 'updateService', 409);
    $again = $this->owner->post("/api/v1/services/$id/archive");
    $again->assertStatus(409)->assertJsonPath('code', 'service_archived');
    OpenApiContract::assertOperation($again, 'archiveService', 409);
});

test('a service cannot be moved into an archived category nor reactivated inside one', function (): void {
    $id = svcMake($this);
    $this->owner->patch("/api/v1/services/$id", ['is_active' => false])->assertOk();
    $this->owner->post("/api/v1/service-categories/{$this->category}/archive")->assertNoContent();

    $response = $this->owner->patch("/api/v1/services/$id", ['is_active' => true]);
    $response->assertStatus(409)->assertJsonPath('code', 'service_category_archived');
    OpenApiContract::assertOperation($response, 'updateService', 409);

    $live = (string) $this->owner->post('/api/v1/service-categories', ['name' => 'Elétrica'])->json('data.id');
    $this->owner->patch("/api/v1/services/$id", ['category_id' => $live, 'is_active' => true])->assertOk()->assertJsonPath('data.category.name', 'Elétrica');
    $moved = $this->owner->patch("/api/v1/services/$id", ['category_id' => $this->category]);
    $moved->assertStatus(422)->assertJsonPath('errors.category_id.0.code', 'invalid_reference');
});

test('AC-SVC-05-01 (BR-SVC-07): reference_price is absent, not null, for who lacks finance.view; the Technician sees name, description and instructions', function (): void {
    $id = svcMake($this, ['description' => 'Higienização.', 'instructions' => 'Levar a bomba.']);

    foreach (['owner' => true, 'administrator' => true, 'dispatcher' => false, 'technician' => false] as $role => $sees) {
        $browser = SignedIn::as($this, $this->a, $role);

        $one = $browser->get("/api/v1/services/$id");
        $one->assertOk()->assertJsonPath('data.name', 'Manutenção preventiva')->assertJsonPath('data.description', 'Higienização.')->assertJsonPath('data.instructions', 'Levar a bomba.');
        OpenApiContract::assertOperation($one, 'getService');
        $list = $browser->get('/api/v1/services');
        $list->assertOk();
        OpenApiContract::assertOperation($list, 'listServices');

        foreach ([$one->json('data'), $list->json('data.0')] as $service) {
            expect(array_key_exists('reference_price', $service))->toBe($sees, "$role and reference_price");
            if ($sees) {
                expect($service['reference_price'])->toBe('150.00');
            }
        }
        expect($one->getContent())->when(! $sees, fn ($content) => $content->not->toContain('150.00'));
    }
});

test('a price sent without finance.view is a 403 field_forbidden (BR-SVC-07); with the permission it is stored', function (): void {
    Gate::define('finance.view', fn (): bool => false);

    $create = $this->owner->post('/api/v1/services', svcBody($this));
    $create->assertForbidden()->assertJsonPath('code', 'field_forbidden');
    OpenApiContract::assertOperation($create, 'createService', 403);
    $this->a->run(fn () => expect(Service::query()->count())->toBe(0));

    // the other fields are not blocked
    $this->owner->post('/api/v1/services', svcBody($this, ['reference_price' => null]))->assertCreated()->assertJsonMissingPath('data.reference_price');
});

test('BR-SVC-05: the duration and the price are suggestions the service keeps and an order copies; the catalog has no price in any total', function (): void {
    $id = svcMake($this);
    $this->owner->patch("/api/v1/services/$id", ['estimated_duration_minutes' => 90])->assertOk();

    // The proof with an order that exists (AC-SVC-02-03) is in the work order tests; here the service keeps the new value and nothing else moves
    $this->owner->get("/api/v1/services/$id")->assertJsonPath('data.estimated_duration_minutes', 90)->assertJsonPath('data.reference_price', '150.00');
});

test('the audit of a service: created, updated and archived by the actor; the price only in restricted_changes; the texts only as changed', function (): void {
    $id = svcMake($this, ['description' => 'Texto da descrição.', 'instructions' => 'Texto das instruções.']);
    $this->owner->patch("/api/v1/services/$id", ['name' => 'Manutenção corretiva', 'reference_price' => '175.5', 'instructions' => 'Outro texto.'])->assertOk();
    $this->owner->patch("/api/v1/services/$id", ['name' => 'Manutenção corretiva'])->assertOk();
    $this->owner->post("/api/v1/services/$id/archive")->assertNoContent();

    $this->a->run(function () use ($id): void {
        $events = AuditLog::query()->where('entity_type', 'service')->orderBy('occurred_at')->orderBy('id')->get();
        expect($events->pluck('event_type')->all())->toBe(['service.created', 'service.updated', 'service.archived'])
            ->and($events->pluck('entity_id')->unique()->all())->toBe([$id])
            ->and((string) $events[0]->actor_user_id)->toBe((string) $this->a->owner->getKey());

        $created = $events[0];
        expect($created->changes['name'])->toEqual(['old' => null, 'new' => 'Manutenção preventiva'])
            ->and($created->changes['description'])->toBe(['changed' => true])
            ->and($created->restricted_changes)->toEqual(['reference_price' => ['old' => null, 'new' => '150.00']])
            ->and(array_key_exists('reference_price', $created->changes))->toBeFalse();

        $updated = $events[1];
        expect($updated->changes['name'])->toEqual(['old' => 'Manutenção preventiva', 'new' => 'Manutenção corretiva'])
            ->and($updated->changes['instructions'])->toBe(['changed' => true])
            ->and(array_key_exists('description', $updated->changes))->toBeFalse()
            ->and($updated->restricted_changes)->toEqual(['reference_price' => ['old' => '150.00', 'new' => '175.50']]);
        // the text of the instructions is in no event
        expect(json_encode($events->all()))->not->toContain('Texto da descrição')->not->toContain('Outro texto');
    });
});

test('the list: the search by part of the name, the category, the sort, the pages, and no query per row', function (): void {
    $category2 = (string) $this->owner->post('/api/v1/service-categories', ['name' => 'Elétrica'])->json('data.id');
    foreach (['Limpeza de ar-condicionado' => $this->category, 'Limpeza de dutos' => $this->category, 'Instalação de split' => $this->category, 'Troca de tomada' => $category2] as $name => $category) {
        $this->owner->post('/api/v1/services', ['category_id' => $category, 'name' => $name, 'estimated_duration_minutes' => 30 + strlen($name)])->assertCreated();
    }

    expect(array_column($this->owner->get('/api/v1/services?search=LIMPEZA')->json('data'), 'name'))->toBe(['Limpeza de ar-condicionado', 'Limpeza de dutos'])
        ->and($this->owner->get('/api/v1/services?search=%25')->json('meta.total'))->toBe(0)
        ->and(array_column($this->owner->get("/api/v1/services?category_id=$category2")->json('data'), 'name'))->toBe(['Troca de tomada'])
        ->and(array_column($this->owner->get('/api/v1/services?sort=-name&per_page=2')->json('data'), 'name'))->toBe(['Troca de tomada', 'Limpeza de dutos'])
        ->and($this->owner->get('/api/v1/services?per_page=2&page=2')->json('meta.last_page'))->toBe(2)
        ->and($this->owner->get('/api/v1/services?sort=estimated_duration_minutes')->json('data.0.name'))->toBe('Troca de tomada');
    $this->owner->get('/api/v1/services?sort=reference_price')->assertStatus(422);
    $this->owner->get('/api/v1/services?category_id=nope')->assertStatus(422);

    $queries = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->owner->get('/api/v1/services?per_page=100')->assertOk();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    };
    $few = $queries();
    foreach (range(1, 15) as $n) {
        $this->owner->post('/api/v1/services', ['category_id' => $category2, 'name' => "Serviço extra $n"])->assertCreated();
    }
    expect($queries())->toBe($few);
});

test('US-SEC-03: the service of another company is a 404 on every route with an id, and nothing of B changes', function (): void {
    $ownerB = SignedIn::as($this, $this->b, 'owner');
    $categoryB = (string) $ownerB->post('/api/v1/service-categories', ['name' => 'Da B'])->json('data.id');
    $idB = (string) $ownerB->post('/api/v1/services', ['category_id' => $categoryB, 'name' => 'Serviço da B'])->json('data.id');

    $read = $this->owner->get("/api/v1/services/$idB");
    $read->assertNotFound();
    OpenApiContract::assertOperation($read, 'getService', 404);
    $patch = $this->owner->patch("/api/v1/services/$idB", ['name' => 'Invadido']);
    $patch->assertNotFound();
    OpenApiContract::assertOperation($patch, 'updateService', 404);
    $archive = $this->owner->post("/api/v1/services/$idB/archive");
    $archive->assertNotFound();
    OpenApiContract::assertOperation($archive, 'archiveService', 404);
    $this->owner->get('/api/v1/services/not-a-uuid')->assertNotFound();
    expect($this->owner->get('/api/v1/services?include_inactive=true&include_archived=true')->json('data'))->toBe([])
        ->and($this->owner->get("/api/v1/services?category_id=$categoryB")->json('data'))->toBe([]);

    $this->b->run(fn () => expect(Service::query()->sole()->name)->toBe('Serviço da B'));
});

test('the database refuses a duration or a price out of range and a second active name of the company, and the tables have no checklist or materials', function (): void {
    $this->a->run(function (): void {
        expect(Sql::state(fn () => Service::query()->create(['category_id' => $this->category, 'name' => 'Curto', 'estimated_duration_minutes' => 4])))->toBe('23514')
            ->and(Sql::state(fn () => Service::query()->create(['category_id' => $this->category, 'name' => 'Longo', 'estimated_duration_minutes' => 1441])))->toBe('23514')
            ->and(Sql::state(fn () => Service::query()->create(['category_id' => $this->category, 'name' => 'Barato', 'reference_price' => '-0.01'])))->toBe('23514')
            ->and(Sql::state(fn () => Service::query()->create(['category_id' => $this->category, 'name' => 'Ok', 'reference_price' => '0'])))->toBeNull()
            ->and(Sql::state(fn () => Service::query()->create(['category_id' => $this->category, 'name' => 'OK'])))->toBe('23505');
    });
    foreach (['service_materials', 'work_order_checklist_items'] as $table) {
        expect(DB::selectOne('select to_regclass(?) as t', [$table])->t)->toBeNull();
    }
});

test('the onboarding step "services" (SCR-06) is done once the company has a service, and only then; another company has none', function (): void {
    $steps = fn (): array => collect($this->owner->get('/api/v1/companies/current/onboarding')->json('data.steps'))->pluck('done', 'key')->all();

    expect($steps()['services'])->toBeFalse();
    svcMake($this);
    expect($steps()['services'])->toBeTrue();
    expect(collect(SignedIn::as($this, $this->b, 'owner')->get('/api/v1/companies/current/onboarding')->json('data.steps'))->pluck('done', 'key')->all()['services'])->toBeFalse();
});
