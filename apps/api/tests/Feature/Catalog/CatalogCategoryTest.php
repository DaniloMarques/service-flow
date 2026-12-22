<?php

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Catalog\Models\Service;
use App\Modules\Catalog\Models\ServiceCategory;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\Support\OpenApiContract;
use Tests\Support\ResetValkey;
use Tests\Support\SignedIn;
use Tests\Support\Sql;
use Tests\Support\Tenants;

// US-SVC-01 (AC-SVC-01-01, 02) and the categories of US-SVC-04 (LAC-09): the unique name per company whatever the case, the closed
// schema, the active flag, the list with the count of services, the archive with its 409, and the isolation between companies.

uses(DatabaseTransactions::class);

beforeEach(function (): void {
    ResetValkey::sessionsAndLimits();
    $this->a = Tenants::create('Empresa A');
    $this->b = Tenants::create('Empresa B');
    foreach (['administrator', 'dispatcher', 'technician'] as $role) {
        $this->a->addMember($role);
    }
    $this->owner = SignedIn::as($this, $this->a, 'owner');
});

/** A category made through the API as the owner of A; its id. */
function catMake(object $test, string $name = 'Climatização', array $extra = []): string
{
    $response = $test->owner->post('/api/v1/service-categories', ['name' => $name, ...$extra]);
    $response->assertCreated();

    return (string) $response->json('data.id');
}

test('AC-SVC-01-01: the name is unique among the categories that are not archived, whatever the case; the other company may use it', function (): void {
    $response = $this->owner->post('/api/v1/service-categories', ['name' => 'Ar-condicionado']);
    $response->assertCreated()
        ->assertJsonPath('data.name', 'Ar-condicionado')->assertJsonPath('data.sort_order', 0)->assertJsonPath('data.is_active', true)
        ->assertJsonPath('data.services_count', 0)->assertJsonPath('data.archived_at', null)
        ->assertHeader('Location', '/api/v1/service-categories/'.$response->json('data.id'));
    OpenApiContract::assertOperation($response, 'createServiceCategory');

    $duplicate = $this->owner->post('/api/v1/service-categories', ['name' => 'ar-CONDICIONADO']);
    $duplicate->assertStatus(409)->assertJsonPath('code', 'service_category_name_taken');
    OpenApiContract::assertOperation($duplicate, 'createServiceCategory', 409);

    $adminB = SignedIn::as($this, $this->b, 'owner');
    $adminB->post('/api/v1/service-categories', ['name' => 'Ar-condicionado'])->assertCreated();
    $this->b->run(fn () => expect(ServiceCategory::query()->count())->toBe(1));

    $this->a->run(function (): void {
        $row = ServiceCategory::query()->sole();
        expect((string) $row->company_id)->toBe($this->a->id());
    });
});

test('the name of an archived category is free again (the unique index is on the active rows)', function (): void {
    $id = catMake($this, 'Elétrica');
    $this->owner->post("/api/v1/service-categories/$id/archive")->assertNoContent();

    $this->owner->post('/api/v1/service-categories', ['name' => 'elétrica'])->assertCreated();
});

test('the registration is validated and the schema is closed: company_id, id, deleted_at and anything else is a 422', function (array $body, string $field, string $code): void {
    $response = $this->owner->post('/api/v1/service-categories', $body);

    $response->assertStatus(422)->assertJsonPath("errors.$field.0.code", $code);
    OpenApiContract::assertOperation($response, 'createServiceCategory', 422);
})->with([
    'no name' => [[], 'name', 'required'],
    'a blank name' => [['name' => '   '], 'name', 'required'],
    'a long name' => [['name' => str_repeat('a', 101)], 'name', 'too_long'],
    'a name that is not text' => [['name' => ['x']], 'name', 'invalid_format'],
    'a negative order' => [['name' => 'X', 'sort_order' => -1], 'sort_order', 'out_of_range'],
    'an order above the limit' => [['name' => 'X', 'sort_order' => 100001], 'sort_order', 'out_of_range'],
    'an order that is text' => [['name' => 'X', 'sort_order' => 'a'], 'sort_order', 'invalid_format'],
    'an active flag that is text' => [['name' => 'X', 'is_active' => 'sim'], 'is_active', 'invalid_format'],
    'a forged company' => [['name' => 'X', 'company_id' => '0193a5c2-7b1e-712c-9a1b-00000000012c'], 'company_id', 'field_not_allowed'],
    'a forged id' => [['name' => 'X', 'id' => '0193a5c2-7b1e-712c-9a1b-00000000012c'], 'id', 'field_not_allowed'],
    'a forged archive date' => [['name' => 'X', 'deleted_at' => '2020-01-01T00:00:00Z'], 'deleted_at', 'field_not_allowed'],
    'a count the server owns' => [['name' => 'X', 'services_count' => 9], 'services_count', 'field_not_allowed'],
]);

test('a category is created in the company of the session, whatever the body says', function (): void {
    catMake($this, 'Só minha');

    $this->a->run(fn () => expect(ServiceCategory::query()->count())->toBe(1));
    $this->b->run(fn () => expect(ServiceCategory::query()->count())->toBe(0));
});

test('AC-SVC-01-01 (2): the order and the active flag are kept; editing renames, reorders and inactivates', function (): void {
    $id = catMake($this, 'Climatização', ['sort_order' => 5]);

    $response = $this->owner->patch("/api/v1/service-categories/$id", ['name' => 'Climatização e ventilação', 'sort_order' => 2, 'is_active' => false]);

    $response->assertOk()->assertJsonPath('data.name', 'Climatização e ventilação')->assertJsonPath('data.sort_order', 2)->assertJsonPath('data.is_active', false);
    OpenApiContract::assertOperation($response, 'updateServiceCategory');

    // the same name with another case is the category itself, not a duplicate
    $this->owner->patch("/api/v1/service-categories/$id", ['name' => 'CLIMATIZAÇÃO E VENTILAÇÃO'])->assertOk();
    // an empty body is a 422
    $empty = $this->owner->patch("/api/v1/service-categories/$id", []);
    $empty->assertStatus(422);
    OpenApiContract::assertOperation($empty, 'updateServiceCategory', 422);
});

test('renaming into the name of another category is a 409, and an archived category cannot be edited', function (): void {
    catMake($this, 'Elétrica');
    $id = catMake($this, 'Hidráulica');

    $taken = $this->owner->patch("/api/v1/service-categories/$id", ['name' => 'elétrica']);
    $taken->assertStatus(409)->assertJsonPath('code', 'service_category_name_taken');
    OpenApiContract::assertOperation($taken, 'updateServiceCategory', 409);

    $this->owner->post("/api/v1/service-categories/$id/archive")->assertNoContent();
    $archived = $this->owner->patch("/api/v1/service-categories/$id", ['name' => 'Outra']);
    $archived->assertStatus(409)->assertJsonPath('code', 'service_category_archived');
    OpenApiContract::assertOperation($archived, 'updateServiceCategory', 409);
});

test('the list: only the active ones by default, the order, the count of services that are not archived, the filters and the sort', function (): void {
    $first = catMake($this, 'Climatização', ['sort_order' => 1]);
    $second = catMake($this, 'Elétrica', ['sort_order' => 0]);
    $inactive = catMake($this, 'Hidráulica', ['is_active' => false]);
    $archived = catMake($this, 'Antiga');
    $this->owner->post("/api/v1/service-categories/$archived/archive")->assertNoContent();
    foreach (['Split', 'Chiller'] as $name) {
        $this->owner->post('/api/v1/services', ['category_id' => $first, 'name' => $name])->assertCreated();
    }
    $gone = $this->owner->post('/api/v1/services', ['category_id' => $first, 'name' => 'Apagado'])->json('data.id');
    $this->owner->post("/api/v1/services/$gone/archive")->assertNoContent();

    $list = $this->owner->get('/api/v1/service-categories');
    $list->assertOk();
    OpenApiContract::assertOperation($list, 'listServiceCategories');
    expect(array_column($list->json('data'), 'name'))->toBe(['Elétrica', 'Climatização'])
        ->and($list->json('data.1.services_count'))->toBe(2)
        ->and($list->json('meta.total'))->toBe(2);

    expect(array_column($this->owner->get('/api/v1/service-categories?include_inactive=true')->json('data'), 'name'))->toBe(['Elétrica', 'Hidráulica', 'Climatização'])
        ->and(array_column($this->owner->get('/api/v1/service-categories?include_inactive=true&include_archived=true')->json('data'), 'name'))->toContain('Antiga')
        ->and(array_column($this->owner->get('/api/v1/service-categories?sort=-name')->json('data'), 'name'))->toBe(['Elétrica', 'Climatização']);
    $this->owner->get('/api/v1/service-categories?sort=company_id')->assertStatus(422);
    $this->owner->get('/api/v1/service-categories?per_page=101')->assertStatus(422);
    unset($second, $inactive);
});

test('the categories are readable by every role of the company, even the Technician (US-SVC-05)', function (): void {
    catMake($this, 'Climatização');

    foreach (['administrator', 'dispatcher', 'technician'] as $role) {
        $response = SignedIn::as($this, $this->a, $role)->get('/api/v1/service-categories');
        $response->assertOk()->assertJsonCount(1, 'data');
        OpenApiContract::assertOperation($response, 'listServiceCategories');
    }
});

test('LAC-09 (US-SVC-04): a category with an active service is not archived (409); with only inactive or archived services it is', function (): void {
    $id = catMake($this, 'Climatização');
    $service = $this->owner->post('/api/v1/services', ['category_id' => $id, 'name' => 'Split'])->json('data.id');

    $blocked = $this->owner->post("/api/v1/service-categories/$id/archive");
    $blocked->assertStatus(409)->assertJsonPath('code', 'service_category_has_active_services');
    OpenApiContract::assertOperation($blocked, 'archiveServiceCategory', 409);
    $this->a->run(fn () => expect(ServiceCategory::query()->whereKey($id)->exists())->toBeTrue());

    $this->owner->patch("/api/v1/services/$service", ['is_active' => false])->assertOk();
    $ok = $this->owner->post("/api/v1/service-categories/$id/archive");
    $ok->assertNoContent();
    OpenApiContract::assertOperation($ok, 'archiveServiceCategory', 204);

    $this->a->run(function () use ($id, $service): void {
        expect(ServiceCategory::query()->whereKey($id)->exists())->toBeFalse()
            ->and(ServiceCategory::withTrashed()->whereKey($id)->exists())->toBeTrue()
            ->and(Service::query()->whereKey($service)->exists())->toBeTrue();
    });

    $again = $this->owner->post("/api/v1/service-categories/$id/archive");
    $again->assertStatus(409)->assertJsonPath('code', 'service_category_archived');
    OpenApiContract::assertOperation($again, 'archiveServiceCategory', 409);
});

test('the categories write no audit event: they are not in the catalog of data-model.md 6.3', function (): void {
    $id = catMake($this, 'Climatização');
    $this->owner->patch("/api/v1/service-categories/$id", ['name' => 'Outra'])->assertOk();
    $this->owner->post("/api/v1/service-categories/$id/archive")->assertNoContent();

    $this->a->run(fn () => expect(AuditLog::query()->where('entity_type', 'service_category')->count())->toBe(0));
});

test('US-SEC-03: the category of another company is a 404 on every route with an id, and nothing of B changes', function (): void {
    $ownerB = SignedIn::as($this, $this->b, 'owner');
    $idB = (string) $ownerB->post('/api/v1/service-categories', ['name' => 'Da B'])->json('data.id');

    $patch = $this->owner->patch("/api/v1/service-categories/$idB", ['name' => 'Invadida']);
    $patch->assertNotFound();
    OpenApiContract::assertOperation($patch, 'updateServiceCategory', 404);
    $archive = $this->owner->post("/api/v1/service-categories/$idB/archive");
    $archive->assertNotFound();
    OpenApiContract::assertOperation($archive, 'archiveServiceCategory', 404);
    $this->owner->patch('/api/v1/service-categories/not-a-uuid', ['name' => 'X'])->assertNotFound();
    $this->owner->post('/api/v1/service-categories/'.Str::uuid7().'/archive')->assertNotFound();

    $this->b->run(fn () => expect(ServiceCategory::query()->sole()->name)->toBe('Da B'));
    // the list of A does not show the category of B
    expect($this->owner->get('/api/v1/service-categories')->json('data'))->toBe([]);
});

test('the database refuses what the API should not send: a blank name, an order out of range, a second active name, a service of a category of another company', function (): void {
    $categoryB = $this->b->run(fn () => ServiceCategory::query()->create(['name' => 'Da B'])->getKey());

    $this->a->run(function () use ($categoryB): void {
        $first = ServiceCategory::query()->create(['name' => 'Climatização']);

        expect(Sql::state(fn () => ServiceCategory::query()->create(['name' => '  '])))->toBe('23514');
        expect(Sql::state(fn () => ServiceCategory::query()->create(['name' => 'Outra', 'sort_order' => 100001])))->toBe('23514');
        expect(Sql::state(fn () => ServiceCategory::query()->create(['name' => 'CLIMATIZAÇÃO'])))->toBe('23505');
        // the composite key: the category of B is not a category of A, even though the row exists
        expect(Sql::state(fn () => Service::query()->create(['category_id' => $categoryB, 'name' => 'X'])))->toBe('23503');
        expect(Sql::state(fn () => Service::query()->create(['category_id' => $first->getKey(), 'name' => 'X'])))->toBeNull();
    });
});
