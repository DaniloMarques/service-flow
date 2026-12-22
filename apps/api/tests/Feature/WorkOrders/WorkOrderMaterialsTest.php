<?php

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Tenancy\Models\Company;
use App\Modules\WorkOrders\Models\WorkOrderMaterial;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Flow;
use Tests\Support\OpenApiContract;
use Tests\Support\Orders;
use Tests\Support\ResetValkey;
use Tests\Support\SignedIn;
use Tests\Support\Tenant;
use Tests\Support\Tenants;

// US-WO-31 (materials: a plain record), US-WO-24 (closed and cancelled are read only), only from the visit until the closing
// (money and quantities as decimal strings), BR-WO-44, BR-PER-07 (the cost is for `finance.view`), BR-SEC-09 (the total is never an input), BR-AUD-05
// (the cost is only in `restricted_changes`), BR-TEN-13: `GET`, `POST`, `PATCH` and `DELETE /work-orders/{id}/materials`.

uses(DatabaseTransactions::class);

beforeEach(function (): void {
    ResetValkey::sessionsAndLimits();
    config(['serviceflow.rate_limits.api_authenticated_per_user_per_minute' => 1000000]);
    $this->a = Tenants::create('Empresa A');
    $this->b = Tenants::create('Empresa B');
    $this->fx = Orders::fixtures($this->a);
    $this->tech = Orders::technician($this->a);
    $this->owner = SignedIn::as($this, $this->a, 'owner');
    $this->order = Flow::order($this->a, $this->fx, 'in_progress', $this->tech);
});

/** @return list<WorkOrderMaterial> every material of the company, removed ones included, read inside its context */
function allMaterials(Tenant $tenant): array
{
    return $tenant->run(fn (): array => WorkOrderMaterial::query()->orderBy('created_at')->get()->all());
}

/** @return array<string, mixed> */
function material(array $overrides = []): array
{
    return ['description' => 'Gás R410A', 'quantity' => '0.500', 'unit' => 'kg', ...$overrides];
}

test('AC-WO-31-01: the Owner registers a material with the cost, the line cost is computed by the server (half up) and the order counts it', function (): void {
    $response = $this->owner->post("/api/v1/work-orders/$this->order/materials", material(['unit_cost' => '120.50']));

    $response->assertCreated();
    OpenApiContract::assertOperation($response, 'createWorkOrderMaterial', 201);
    expect($response->json('data'))->toMatchArray(['description' => 'Gás R410A', 'quantity' => '0.500', 'unit' => 'kg', 'unit_cost' => '120.50', 'line_cost' => '60.25'])
        ->and($response->json('data.created_by'))->toBe(['id' => (string) $this->a->owner->getKey(), 'name' => $this->a->owner->name])
        ->and($response->headers->get('Location'))->toBe("/api/v1/work-orders/$this->order/materials/".$response->json('data.id'));

    // 2,5 x 10,05 = 25,125: half up is 25,13 (the example of the contract)
    $rounded = $this->owner->post("/api/v1/work-orders/$this->order/materials", material(['quantity' => '2.5', 'unit_cost' => '10.05']));
    expect($rounded->json('data.line_cost'))->toBe('25.13')->and($rounded->json('data.quantity'))->toBe('2.500');

    $list = $this->owner->get("/api/v1/work-orders/$this->order/materials");
    $list->assertOk();
    OpenApiContract::assertOperation($list, 'listWorkOrderMaterials', 200);
    expect($list->json('meta.total'))->toBe(2)->and($this->owner->get("/api/v1/work-orders/$this->order")->json('data.counts.materials'))->toBe(2);
});

test('BR-PER-07: whoever has no finance.view never sees the cost (the keys are not there), and cannot send it (403 field_forbidden, nothing written)', function (string $role): void {
    $this->owner->post("/api/v1/work-orders/$this->order/materials", material(['unit_cost' => '120.50']))->assertCreated();
    $user = SignedIn::as($this, $this->a, $role);
    $this->a->run(fn () => null);

    // the Technician reads only the orders that are his: his own is $this->order (assigned to the profile of the member of the role)
    $list = $user->get("/api/v1/work-orders/$this->order/materials");
    $list->assertOk();
    OpenApiContract::assertOperation($list, 'listWorkOrderMaterials', 200);
    expect($list->json('data.0'))->not->toHaveKeys(['unit_cost', 'line_cost'])->and($list->content())->not->toContain('120.50')->not->toContain('60.25');

    $denied = $user->post("/api/v1/work-orders/$this->order/materials", material(['unit_cost' => '10.00']));
    $denied->assertForbidden();
    OpenApiContract::assertOperation($denied, 'createWorkOrderMaterial', 403);
    expect($denied->json('code'))->toBe('field_forbidden');

    $created = $user->post("/api/v1/work-orders/$this->order/materials", material(['description' => 'Fita de vedação']));
    $created->assertCreated();
    OpenApiContract::assertOperation($created, 'createWorkOrderMaterial', 201);
    expect($created->json('data'))->not->toHaveKeys(['unit_cost', 'line_cost'])->and(allMaterials($this->a))->toHaveCount(2);

    // an edit of the cost field is 403 even with null (the same as the price of a service), and an edit without it passes
    $id = $created->json('data.id');
    foreach ([['unit_cost' => '1.00'], ['unit_cost' => null]] as $body) {
        $patch = $user->patch("/api/v1/work-orders/$this->order/materials/$id", $body);
        $patch->assertForbidden();
        OpenApiContract::assertOperation($patch, 'updateWorkOrderMaterial', 403);
        expect($patch->json('code'))->toBe('field_forbidden');
    }
    $ok = $user->patch("/api/v1/work-orders/$this->order/materials/$id", ['quantity' => '3']);
    $ok->assertOk();
    expect($ok->json('data.quantity'))->toBe('3.000')->and($ok->json('data'))->not->toHaveKeys(['unit_cost', 'line_cost']);
})->with(['technician', 'dispatcher']);

test('the Owner and the Administrator see and write the cost; the Administrator changes the cost of what the Owner registered', function (): void {
    $id = $this->owner->post("/api/v1/work-orders/$this->order/materials", material(['unit_cost' => '120.50']))->json('data.id');
    $admin = SignedIn::as($this, $this->a, 'administrator');

    $response = $admin->patch("/api/v1/work-orders/$this->order/materials/$id", ['unit_cost' => '100.00', 'quantity' => '2']);

    $response->assertOk();
    OpenApiContract::assertOperation($response, 'updateWorkOrderMaterial', 200);
    expect($response->json('data'))->toMatchArray(['quantity' => '2.000', 'unit_cost' => '100.00', 'line_cost' => '200.00']);
    // the cost can be taken away
    expect($admin->patch("/api/v1/work-orders/$this->order/materials/$id", ['unit_cost' => null])->json('data'))->toMatchArray(['unit_cost' => null, 'line_cost' => null]);
});

test('AC-WO-24-01: a material is written in in_progress, waiting and completed; open, assigned and scheduled are action_not_allowed_in_status; closed and cancelled are work_order_locked', function (string $status, int $expected, ?string $code): void {
    $technician = in_array($status, ['open', 'cancelled'], true) ? null : $this->tech;
    $id = Flow::order($this->a, $this->fx, $status, $technician);

    $response = $this->owner->post("/api/v1/work-orders/$id/materials", material());

    $response->assertStatus($expected);
    if ($code === null) {
        OpenApiContract::assertOperation($response, 'createWorkOrderMaterial', 201);

        return;
    }
    OpenApiContract::assertOperation($response, 'createWorkOrderMaterial', 409);
    expect($response->json('code'))->toBe($code)->and($response->json('current_status'))->toBe($status)->and($response->json('action'))->toBe('register_material')
        ->and(allMaterials($this->a))->toBe([]);
})->with([
    ['open', 409, 'action_not_allowed_in_status'],
    ['assigned', 409, 'action_not_allowed_in_status'],
    ['scheduled', 409, 'action_not_allowed_in_status'],
    ['in_progress', 201, null],
    ['waiting', 201, null],
    ['completed', 201, null],
    ['closed', 409, 'work_order_locked'],
    ['cancelled', 409, 'work_order_locked'],
]);

test('edit and removal follow the same states, even for a material registered before (the order went back to scheduled by T15, or was closed or cancelled)', function (string $then, int $expected, ?string $code): void {
    $id = Flow::order($this->a, $this->fx, 'in_progress', $this->tech);
    $material = $this->owner->post("/api/v1/work-orders/$id/materials", material(['unit_cost' => '10.00']))->json('data.id');
    match ($then) {
        'waiting' => Flow::do($this->a, $id, 'pause'),
        'scheduled' => collect(['pause', 'reschedule_visit'])->each(fn (string $action) => Flow::do($this->a, $id, $action)),
        'completed' => Flow::do($this->a, $id, 'complete'),
        'closed' => collect(['complete', 'close'])->each(fn (string $action) => Flow::do($this->a, $id, $action)),
        'cancelled' => Flow::do($this->a, $id, 'cancel'),
        default => null,
    };

    $patch = $this->owner->patch("/api/v1/work-orders/$id/materials/$material", ['quantity' => '9']);
    $delete = $this->owner->delete("/api/v1/work-orders/$id/materials/$material");

    if ($code === null) {
        $patch->assertOk();
        $delete->assertNoContent();
        OpenApiContract::assertOperation($delete, 'deleteWorkOrderMaterial', 204);

        return;
    }
    $patch->assertStatus(409);
    $delete->assertStatus(409);
    OpenApiContract::assertOperation($patch, 'updateWorkOrderMaterial', 409);
    OpenApiContract::assertOperation($delete, 'deleteWorkOrderMaterial', 409);
    expect($patch->json('code'))->toBe($code)->and($delete->json('code'))->toBe($code)
        ->and(allMaterials($this->a)[0])->toMatchArray(['quantity' => '0.500'])->and(allMaterials($this->a)[0]->deleted_at)->toBeNull()
        // what is read stays readable
        ->and($this->owner->get("/api/v1/work-orders/$id/materials")->json('meta.total'))->toBe(1);
})->with([
    ['in_progress', 200, null],
    ['waiting', 200, null],
    ['completed', 200, null],
    ['scheduled', 409, 'action_not_allowed_in_status'],
    ['closed', 409, 'work_order_locked'],
    ['cancelled', 409, 'work_order_locked'],
]);

test('the database refuses a material under a closed order too, whatever the application does (a trigger)', function (): void {
    $id = Flow::order($this->a, $this->fx, 'in_progress', $this->tech);
    $material = $this->owner->post("/api/v1/work-orders/$id/materials", material())->json('data.id');
    collect(['complete', 'close'])->each(fn (string $action) => Flow::do($this->a, $id, $action));

    // each statement in its own savepoint: the first refusal would abort the test transaction for the second
    $insert = fn () => $this->a->run(fn () => DB::transaction(fn () => WorkOrderMaterial::query()->forceCreate(['work_order_id' => $id, 'description' => 'x', 'quantity' => '1', 'created_by' => (string) $this->a->owner->getKey()])));
    $update = fn () => $this->a->run(fn () => DB::transaction(fn () => WorkOrderMaterial::query()->whereKey($material)->update(['quantity' => '2'])));

    expect($insert)->toThrow(QueryException::class, 'read only')
        ->and($update)->toThrow(QueryException::class, 'read only');
});

test('AC-WO-31-02: quantity and cost are validated: zero, negative, too many decimals, a JSON number, a product above the ceiling; the ceiling itself is accepted', function (): void {
    $uri = "/api/v1/work-orders/$this->order/materials";

    foreach ([
        'zero' => [material(['quantity' => '0']), 'quantity', 'out_of_range'],
        'zero decimals' => [material(['quantity' => '0.000']), 'quantity', 'out_of_range'],
        'negative' => [material(['quantity' => '-1']), 'quantity', 'invalid_format'],
        'four decimals' => [material(['quantity' => '1.2345']), 'quantity', 'invalid_format'],
        'eight digits' => [material(['quantity' => '12345678']), 'quantity', 'invalid_format'],
        'comma' => [material(['quantity' => '1,5']), 'quantity', 'invalid_format'],
        'a JSON number' => [material(['quantity' => 2.5]), 'quantity', 'invalid_format'],
        'a JSON number as cost' => [material(['unit_cost' => 10.5]), 'unit_cost', 'invalid_format'],
        'cost with three decimals' => [material(['unit_cost' => '10.555']), 'unit_cost', 'invalid_format'],
        'negative cost' => [material(['unit_cost' => '-1.00']), 'unit_cost', 'invalid_format'],
        'a product above the ceiling' => [material(['quantity' => '9999999.999', 'unit_cost' => '9999999999.99']), 'unit_cost', 'out_of_range'],
        'no description' => [['quantity' => '1'], 'description', 'required'],
        'a description of blanks' => [material(['description' => '   ']), 'description', 'required'],
        'a long description' => [material(['description' => str_repeat('a', 256)]), 'description', 'too_long'],
        'a long unit' => [material(['unit' => str_repeat('u', 21)]), 'unit', 'too_long'],
    ] as $case => [$body, $field, $code]) {
        $response = $this->owner->post($uri, $body);
        $response->assertStatus(422);
        OpenApiContract::assertOperation($response, 'createWorkOrderMaterial', 422);
        expect($response->json("errors.$field.0.code"))->toBe($code, $case);
    }
    expect(allMaterials($this->a))->toBe([]);

    // the total of the line is not an input (BR-SEC-09), nor is anything else that is not in the contract
    foreach (['line_cost' => '5.00', 'total' => '5.00', 'company_id' => (string) $this->b->company->getKey(), 'created_by' => (string) $this->b->owner->getKey(), 'work_order_id' => (string) Str::uuid()] as $field => $value) {
        $this->owner->post($uri, material([$field => $value]))->assertStatus(422)->assertJsonPath("errors.$field.0.code", 'field_not_allowed');
    }

    // exactly the ceiling is a valid line: 1 x 9999999999.99
    $edge = $this->owner->post($uri, material(['quantity' => '1', 'unit_cost' => '9999999999.99']));
    $edge->assertCreated();
    expect($edge->json('data.line_cost'))->toBe('9999999999.99');
});

test('AC-WO-31-03: a quantity edit that takes the product above the ceiling is a 422, and the Technician is not told which number is too big', function (): void {
    $id = $this->owner->post("/api/v1/work-orders/$this->order/materials", material(['quantity' => '1', 'unit_cost' => '9999999999.99']))->json('data.id');
    $technician = SignedIn::as($this, $this->a, 'technician');

    $response = $technician->patch("/api/v1/work-orders/$this->order/materials/$id", ['quantity' => '2']);

    $response->assertStatus(422);
    expect($response->json('errors'))->toHaveKey('quantity')->not->toHaveKey('unit_cost')
        ->and(allMaterials($this->a)[0]->quantity)->toBe('1.000');
});

test('PATCH is partial: only what is sent changes, an empty body is 422, and the audit has what changed', function (): void {
    $id = $this->owner->post("/api/v1/work-orders/$this->order/materials", material(['unit_cost' => '120.50']))->json('data.id');

    $this->owner->patch("/api/v1/work-orders/$this->order/materials/$id", [])->assertStatus(422);
    $response = $this->owner->patch("/api/v1/work-orders/$this->order/materials/$id", ['description' => 'Gás R32', 'unit' => null]);

    $response->assertOk();
    expect($response->json('data'))->toMatchArray(['description' => 'Gás R32', 'unit' => null, 'quantity' => '0.500', 'unit_cost' => '120.50', 'line_cost' => '60.25']);
    $same = $this->owner->patch("/api/v1/work-orders/$this->order/materials/$id", ['description' => 'Gás R32']);
    $same->assertOk();

    $events = $this->a->run(fn () => AuditLog::query()->where('event_type', 'work_order.material_updated')->get());
    // the second PATCH changed nothing: no event
    expect($events)->toHaveCount(1)->and($events[0]->changes)->toEqual(['description' => ['old' => 'Gás R410A', 'new' => 'Gás R32'], 'unit' => ['old' => 'kg', 'new' => null]])
        ->and($events[0]->restricted_changes)->toBeNull();
});

test('BR-AUD-05: the events keep the cost only in restricted_changes, and the timeline shows it to finance.view alone', function (): void {
    $id = $this->owner->post("/api/v1/work-orders/$this->order/materials", material(['unit_cost' => '120.50']))->json('data.id');
    $this->owner->patch("/api/v1/work-orders/$this->order/materials/$id", ['quantity' => '2'])->assertOk();
    $this->owner->delete("/api/v1/work-orders/$this->order/materials/$id")->assertNoContent();

    $events = $this->a->run(fn () => AuditLog::query()->whereIn('event_type', ['work_order.material_added', 'work_order.material_updated', 'work_order.material_removed'])->orderBy('occurred_at')->get());
    expect($events->pluck('event_type')->all())->toBe(['work_order.material_added', 'work_order.material_updated', 'work_order.material_removed']);

    [$added, $updated, $removed] = $events->all();
    expect($added->changes)->toEqual(['description' => ['old' => null, 'new' => 'Gás R410A'], 'quantity' => ['old' => null, 'new' => '0.500'], 'unit' => ['old' => null, 'new' => 'kg']])
        ->and($added->restricted_changes)->toEqual(['unit_cost' => ['old' => null, 'new' => '120.50'], 'line_cost' => ['old' => null, 'new' => '60.25']])
        ->and($updated->changes)->toEqual(['quantity' => ['old' => '0.500', 'new' => '2.000']])
        ->and($updated->restricted_changes)->toEqual(['line_cost' => ['old' => '60.25', 'new' => '241.00']])
        ->and($removed->changes)->toEqual(['description' => ['old' => 'Gás R410A', 'new' => null], 'quantity' => ['old' => '2.000', 'new' => null], 'unit' => ['old' => 'kg', 'new' => null]])
        ->and($removed->restricted_changes)->toEqual(['unit_cost' => ['old' => '120.50', 'new' => null], 'line_cost' => ['old' => '241.00', 'new' => null]]);

    // the plain columns of the events never carry a cost
    foreach ($events as $event) {
        expect(json_encode($event->changes))->not->toContain('120.50')->not->toContain('unit_cost')->not->toContain('line_cost');
    }

    $admin = SignedIn::as($this, $this->a, 'administrator')->get("/api/v1/work-orders/$this->order/history")->content();
    $dispatcher = SignedIn::as($this, $this->a, 'dispatcher')->get("/api/v1/work-orders/$this->order/history")->content();
    $technician = SignedIn::as($this, $this->a, 'technician')->get("/api/v1/work-orders/$this->order/history")->content();
    expect($admin)->toContain('120.50')->and($dispatcher)->not->toContain('120.50')->not->toContain('line_cost')->and($technician)->not->toContain('120.50')->not->toContain('line_cost');
});

test('BR-TEN-13: the first cost ever written locks the currency of the company; a material without a cost does not', function (): void {
    $this->owner->post("/api/v1/work-orders/$this->order/materials", material())->assertCreated();
    expect($this->a->run(fn () => Company::query()->whereKey($this->a->id())->value('currency_locked_at')))->toBeNull();

    $this->owner->post("/api/v1/work-orders/$this->order/materials", material(['unit_cost' => '1.00']))->assertCreated();

    expect($this->a->run(fn () => Company::query()->whereKey($this->a->id())->value('currency_locked_at')))->not->toBeNull()
        // the other company is untouched
        ->and($this->b->run(fn () => Company::query()->whereKey($this->b->id())->value('currency_locked_at')))->toBeNull();
});

test('US-WO-31: a removed material is soft deleted, leaves the list and the count, and a second removal is 404', function (): void {
    $id = $this->owner->post("/api/v1/work-orders/$this->order/materials", material())->json('data.id');
    $this->owner->post("/api/v1/work-orders/$this->order/materials", material(['description' => 'Parafuso']))->assertCreated();

    $this->owner->delete("/api/v1/work-orders/$this->order/materials/$id")->assertNoContent();

    expect(array_column($this->owner->get("/api/v1/work-orders/$this->order/materials")->json('data'), 'description'))->toBe(['Parafuso'])
        ->and($this->owner->get("/api/v1/work-orders/$this->order")->json('data.counts.materials'))->toBe(1)
        ->and(allMaterials($this->a))->toHaveCount(2)
        ->and(allMaterials($this->a)[0]->deleted_at)->not->toBeNull();
    $this->owner->delete("/api/v1/work-orders/$this->order/materials/$id")->assertNotFound();
    $this->owner->patch("/api/v1/work-orders/$this->order/materials/$id", ['quantity' => '2'])->assertNotFound();
});

test('US-SEC-06: the Technician registers, edits and removes materials only on the orders that are his; any holder of the permission on his order may edit the others', function (): void {
    $technician = SignedIn::as($this, $this->a, 'technician');
    $own = $technician->post("/api/v1/work-orders/$this->order/materials", material());
    $own->assertCreated();

    $other = Flow::order($this->a, $this->fx, 'in_progress', Orders::otherTechnician($this->a));
    $foreignMaterial = $this->owner->post("/api/v1/work-orders/$other/materials", material())->json('data.id');
    foreach ([$other, Flow::order($this->a, $this->fx, 'open'), (string) Str::uuid()] as $id) {
        $technician->get("/api/v1/work-orders/$id/materials")->assertNotFound();
        $technician->post("/api/v1/work-orders/$id/materials", material())->assertNotFound();
    }
    $technician->patch("/api/v1/work-orders/$other/materials/$foreignMaterial", ['quantity' => '5'])->assertNotFound();
    $technician->delete("/api/v1/work-orders/$other/materials/$foreignMaterial")->assertNotFound();

    // on his own order he can edit what the office registered ("quem tem work_orders.materials também remove")
    $officeMaterial = $this->owner->post("/api/v1/work-orders/$this->order/materials", material(['description' => 'Do escritório']))->json('data.id');
    $technician->patch("/api/v1/work-orders/$this->order/materials/$officeMaterial", ['quantity' => '4'])->assertOk();
    $technician->delete("/api/v1/work-orders/$this->order/materials/$officeMaterial")->assertNoContent();
});

test('US-SEC-01 and BR-TEN-04: another company, a material of ANOTHER ORDER of the same company, an id that is not a UUID and an unknown one are the same 404 on every route', function (): void {
    $foreign = Flow::order($this->b, Orders::fixtures($this->b), 'in_progress', Orders::technician($this->b));
    $foreignMaterial = SignedIn::as($this, $this->b, 'owner')->post("/api/v1/work-orders/$foreign/materials", material())->json('data.id');
    $sibling = Flow::order($this->a, $this->fx, 'in_progress', $this->tech);
    $siblingMaterial = $this->owner->post("/api/v1/work-orders/$sibling/materials", material())->json('data.id');
    $mine = $this->owner->post("/api/v1/work-orders/$this->order/materials", material())->json('data.id');
    $unknown = (string) Str::uuid();

    $routes = [
        // the order is not visible
        [$foreign, $foreignMaterial], [$foreign, $mine], ['not-a-uuid', $mine], [$unknown, $mine],
        // the order is mine, the material is not in it
        [$this->order, $foreignMaterial], [$this->order, $siblingMaterial], [$this->order, 'not-a-uuid'], [$this->order, $unknown],
    ];
    foreach ($routes as [$order, $id]) {
        $patch = $this->owner->patch("/api/v1/work-orders/$order/materials/$id", ['quantity' => '2']);
        $delete = $this->owner->delete("/api/v1/work-orders/$order/materials/$id");
        $patch->assertNotFound();
        $delete->assertNotFound();
        OpenApiContract::assertOperation($patch, 'updateWorkOrderMaterial', 404);
        OpenApiContract::assertOperation($delete, 'deleteWorkOrderMaterial', 404);
    }
    foreach ([$foreign, 'not-a-uuid', $unknown] as $order) {
        $read = $this->owner->get("/api/v1/work-orders/$order/materials");
        $write = $this->owner->post("/api/v1/work-orders/$order/materials", material());
        $read->assertNotFound();
        $write->assertNotFound();
        OpenApiContract::assertOperation($read, 'listWorkOrderMaterials', 404);
    }

    // nothing changed in the order of the other company, nor in the sibling
    expect(collect(allMaterials($this->b))->pluck('quantity')->all())->toBe(['0.500'])->and(collect(allMaterials($this->a))->pluck('quantity')->all())->toBe(['0.500', '0.500']);
});

test('the list: sorted by created_at or description, paged, and a field outside the contract or a page above 100 is 422', function (): void {
    foreach (['Cabo', 'Abraçadeira', 'Parafuso'] as $name) {
        $this->owner->post("/api/v1/work-orders/$this->order/materials", material(['description' => $name]))->assertCreated();
    }

    $byName = $this->owner->get("/api/v1/work-orders/$this->order/materials?sort=description&per_page=2");
    expect(array_column($byName->json('data'), 'description'))->toBe(['Abraçadeira', 'Cabo'])->and($byName->json('meta.total'))->toBe(3)->and($byName->json('meta.last_page'))->toBe(2)
        ->and(array_column($this->owner->get("/api/v1/work-orders/$this->order/materials?sort=-description")->json('data'), 'description'))->toBe(['Parafuso', 'Cabo', 'Abraçadeira'])
        ->and(array_column($this->owner->get("/api/v1/work-orders/$this->order/materials")->json('data'), 'description'))->toBe(['Cabo', 'Abraçadeira', 'Parafuso']);
    $this->owner->get("/api/v1/work-orders/$this->order/materials?sort=unit_cost")->assertStatus(422);
    $this->owner->get("/api/v1/work-orders/$this->order/materials?per_page=101")->assertStatus(422);
});

test('US-SEC-12: a description with markup and a name with a direction override are stored and returned as characters; a NUL is 422', function (): void {
    $text = "<script>alert(1)</script> & \u{202E}'\"";

    $response = $this->owner->post("/api/v1/work-orders/$this->order/materials", material(['description' => $text]));

    $response->assertCreated();
    expect($response->json('data.description'))->toBe($text);
    $this->owner->raw('POST', "/api/v1/work-orders/$this->order/materials", '{"description":"a\u0000b","quantity":"1"}', 'application/json')->assertStatus(422);
    expect(allMaterials($this->a))->toHaveCount(1);
});

test('the roles with the permission: the Owner, the Administrator, the Dispatcher and the Technician register; a role without it (the customer role does not exist yet) has no route', function (): void {
    foreach (['owner', 'administrator', 'dispatcher', 'technician'] as $role) {
        SignedIn::as($this, $this->a, $role)->post("/api/v1/work-orders/$this->order/materials", material(['description' => "De $role"]))->assertCreated();
    }

    expect(allMaterials($this->a))->toHaveCount(4);
});
