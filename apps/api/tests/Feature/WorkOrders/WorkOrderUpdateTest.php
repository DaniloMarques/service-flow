<?php

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Customers\Actions\CreateCustomerAddress;
use App\Modules\WorkOrders\Models\WorkOrder;
use App\Modules\WorkOrders\Support\EditableFields;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\OpenApiContract;
use Tests\Support\Orders;
use Tests\Support\ResetValkey;
use Tests\Support\SignedIn;
use Tests\Support\Tenants;

// US-WO-06 and US-WO-07 (AC-WO-06-01 to 03, AC-WO-07-02), US-WO-24 for the fields, BR-WO-25, BR-WO-30, BR-WO-31 and US-SEC-11 (mass assignment):
// the edition of an order over HTTP, with the table of the fields by status and the events that record what was replaced.

uses(DatabaseTransactions::class);

beforeEach(function (): void {
    ResetValkey::sessionsAndLimits();
    $this->a = Tenants::create('Empresa A');
    $this->b = Tenants::create('Empresa B');
    $this->fx = Orders::fixtures($this->a);
    $this->other = Orders::fixtures($this->a, ' Outro');
    $this->disp = SignedIn::as($this, $this->a, 'dispatcher');
    $this->tech = Orders::technician($this->a);
    $this->secondAddress = (string) $this->a->run(fn () => app(CreateCustomerAddress::class)->handle($this->fx['customer'], ['label' => 'Filial', 'street' => 'Rua B', 'city' => 'Campinas', 'state' => 'SP', 'postal_code' => '13010000'])->getKey());
});

/** The status of the table of AC-WO-06-01: an order in it, with the technician it needs. */
function orderIn(object $test, string $status, array $attributes = []): string
{
    return Orders::inStatus($test->a, $test->fx, $status, in_array($status, ['open', 'cancelled'], true) ? null : $test->tech, $attributes);
}

function patchOrder(object $test, string $id, array $body, ?object $as = null): TestResponse
{
    return ($as ?? $test->disp)->patch("/api/v1/work-orders/$id", $body);
}

test('AC-WO-06-01 (BR-WO-30): the field a status allows is a 200, the one it does not is a 409 field_not_editable that lists the fields', function (string $status, string $field, int $expected): void {
    $id = orderIn($this, $status);
    // a value that is a real change for each field: another address, no contact, no equipment, another service, another customer (with its address)
    $body = match ($field) {
        'customer_id' => ['customer_id' => $this->other['customer'], 'address_id' => $this->other['address']],
        'address_id' => ['address_id' => $this->secondAddress],
        'contact_id' => ['contact_id' => null],
        'asset_id' => ['asset_id' => null],
        'service_id' => ['service_id' => $this->other['service']],
        'description' => ['description' => 'Uma descrição nova para a ordem.'],
        'priority' => ['priority' => 'urgent'],
        'due_at' => ['due_at' => now()->addDays(5)->utc()->format('Y-m-d\TH:i:s\Z')],
    };

    $response = patchOrder($this, $id, $body);

    expect($response->getStatusCode())->toBe($expected);
    if ($expected === 409) {
        $response->assertJsonPath('code', in_array($status, ['closed', 'cancelled'], true) ? 'work_order_locked' : 'field_not_editable')->assertJsonPath('current_status', $status);
        OpenApiContract::assertOperation($response, 'updateWorkOrder', 409);
        if (! in_array($status, ['closed', 'cancelled'], true)) {
            expect($response->json('fields'))->toContain($field)->and($response->json('fields'))->toBe(array_values(array_intersect(EditableFields::fields(), $response->json('fields'))));
        }
    } else {
        OpenApiContract::assertOperation($response, 'updateWorkOrder', 200);
    }
})->with(function () {
    // status => the fields it allows (BR-WO-30); every field of the table is tried in every status
    $allowed = [
        'open' => ['customer_id', 'address_id', 'contact_id', 'asset_id', 'service_id', 'description', 'priority', 'due_at'],
        'assigned' => ['address_id', 'contact_id', 'asset_id', 'service_id', 'description', 'priority', 'due_at'],
        'scheduled' => ['address_id', 'contact_id', 'asset_id', 'service_id', 'description', 'priority', 'due_at'],
        'in_progress' => ['description', 'priority', 'due_at'],
        'waiting' => ['description', 'priority', 'due_at'],
        'completed' => [],
        'closed' => [],
        'cancelled' => [],
    ];
    foreach ($allowed as $status => $fields) {
        foreach (['customer_id', 'address_id', 'contact_id', 'asset_id', 'service_id', 'description', 'priority', 'due_at'] as $field) {
            yield "$status, $field" => [$status, $field, in_array($field, $fields, true) ? 200 : 409];
        }
    }
});

test('AC-WO-06-01: number is refused (field_not_allowed), as is every field of the system, and a closed order is a work_order_locked for any body', function (): void {
    $id = orderIn($this, 'open');
    foreach (['number' => 'OS-1', 'status' => 'closed', 'technician_id' => (string) Str::uuid(), 'scheduled_at' => '2030-01-01T10:00:00Z', 'estimated_duration_minutes' => 30, 'company_id' => $this->b->id(), 'source' => 'portal', 'created_by' => (string) Str::uuid(), 'reopen_count' => 3] as $field => $value) {
        $response = patchOrder($this, $id, [$field => $value]);
        $response->assertStatus(422);
        expect($response->json("errors.$field.0.code"))->toBe('field_not_allowed', $field);
    }
    patchOrder($this, $id, [])->assertStatus(422)->assertJsonPath('errors.body.0.code', 'required');

    $this->a->run(function () use ($id): void {
        $order = WorkOrder::query()->findOrFail($id);
        expect($order->status)->toBe('open')->and($order->estimated_duration_minutes)->toBe(60)->and($order->technician_id)->toBeNull();
    });
    foreach (['closed', 'cancelled'] as $status) {
        patchOrder($this, orderIn($this, $status), ['description' => 'Outra descrição qualquer.'])->assertStatus(409)->assertJsonPath('code', 'work_order_locked');
    }
});

test('AC-WO-06-02: changing the customer of an open order clears the contact and the equipment; the address has to be named again', function (): void {
    $id = Orders::create($this->a, $this->fx, ['asset_id' => $this->fx['asset']]);
    expect(patchOrder($this, $id, ['customer_id' => $this->other['customer']])->assertStatus(422)->json('errors.address_id.0.code'))->toBe('required');

    // the address of the other customer is the one that goes with it; the address of the first customer does not
    patchOrder($this, $id, ['customer_id' => $this->other['customer'], 'address_id' => $this->fx['address']])->assertStatus(422)->assertJsonPath('errors.address_id.0.code', 'invalid_reference');

    $response = patchOrder($this, $id, ['customer_id' => $this->other['customer'], 'address_id' => $this->other['address']]);

    $response->assertOk();
    OpenApiContract::assertOperation($response, 'updateWorkOrder', 200);
    expect($response->json('data.customer.id'))->toBe($this->other['customer'])->and($response->json('data.address.id'))->toBe($this->other['address'])
        ->and($response->json('data.contact'))->toBeNull()->and($response->json('data.asset'))->toBeNull();

    $this->a->run(function (): void {
        $changes = AuditLog::query()->where('event_type', 'work_order.field_updated')->sole()->changes;
        expect($changes['customer_id']['new'])->toBe($this->other['customer'])->and($changes['contact_id'])->toEqual(['old' => $this->fx['contact'], 'new' => null])
            ->and($changes['asset_id']['new'])->toBeNull();
    });
});

test('the new customer of an order has to be one that can receive it: archived or of another company is a 422 and the order is unchanged', function (): void {
    $id = Orders::create($this->a, $this->fx);
    $owner = SignedIn::as($this, $this->a, 'owner');
    $owner->post("/api/v1/customers/{$this->other['customer']}/archive")->assertNoContent();
    $fxB = Orders::fixtures($this->b);

    patchOrder($this, $id, ['customer_id' => $this->other['customer'], 'address_id' => $this->other['address']])->assertStatus(422)->assertJsonPath('errors.customer_id.0.code', 'reference_inactive');
    patchOrder($this, $id, ['customer_id' => $fxB['customer'], 'address_id' => $fxB['address']])->assertStatus(422)->assertJsonPath('errors.customer_id.0.code', 'invalid_reference');
    patchOrder($this, $id, ['service_id' => $fxB['service']])->assertStatus(422)->assertJsonPath('errors.service_id.0.code', 'invalid_reference');

    expect($this->a->run(fn () => WorkOrder::query()->findOrFail($id)->customer_id))->toBe($this->fx['customer']);
});

test('BR-SVC-05 and BR-WO-30: changing the service does not copy its duration; an inactive service is refused when it is the new one, but the order keeps one that was archived', function (): void {
    $id = Orders::create($this->a, $this->fx);
    $owner = SignedIn::as($this, $this->a, 'owner');

    $owner->patch('/api/v1/services/'.$this->other['service'], ['is_active' => false])->assertOk();
    patchOrder($this, $id, ['service_id' => $this->other['service']])->assertStatus(422)->assertJsonPath('errors.service_id.0.code', 'reference_inactive');

    $owner->patch('/api/v1/services/'.$this->other['service'], ['is_active' => true, 'estimated_duration_minutes' => 300])->assertOk();
    $changed = patchOrder($this, $id, ['service_id' => $this->other['service']]);
    expect($changed->assertOk()->json('data.service.id'))->toBe($this->other['service'])->and($changed->json('data.estimated_duration_minutes'))->toBe(90);

    // the service of the order is archived: the order still shows it, and an edit that does not change it is not refused
    $owner->post('/api/v1/services/'.$this->other['service'].'/archive')->assertNoContent();
    $edited = patchOrder($this, $id, ['service_id' => $this->other['service'], 'priority' => 'high']);
    expect($edited->assertOk()->json('data.service.name'))->toBe('Limpeza de ar-condicionado Outro')->and($edited->json('data.priority'))->toBe('high');
});

test('AC-WO-06-03: the edition records what it replaced: field_updated for the description, priority_changed and due_at_changed apart, each with old and new', function (): void {
    $id = Orders::create($this->a, $this->fx, ['description' => 'Descrição original do problema.']);
    $due = now()->addDays(4)->utc()->format('Y-m-d\TH:i:s\Z');

    patchOrder($this, $id, ['description' => 'Descrição corrigida do problema.', 'priority' => 'urgent', 'due_at' => $due])->assertOk();

    $this->a->run(function () use ($due): void {
        $events = AuditLog::query()->where('entity_type', 'work_order')->where('event_type', '<>', 'work_order.created')->get()->keyBy('event_type');
        expect($events->keys()->all())->toEqualCanonicalizing(['work_order.field_updated', 'work_order.priority_changed', 'work_order.due_at_changed'])
            ->and($events['work_order.field_updated']->changes)->toEqual(['description' => ['old' => 'Descrição original do problema.', 'new' => 'Descrição corrigida do problema.']])
            ->and($events['work_order.priority_changed']->changes)->toEqual(['priority' => ['old' => 'normal', 'new' => 'urgent']])
            ->and($events['work_order.due_at_changed']->changes)->toEqual(['due_at' => ['old' => null, 'new' => $due]])
            ->and($events['work_order.field_updated']->actor_user_id)->toBe((string) $this->a->members['dispatcher']->getKey());
    });
});

test('AC-WO-07-02: the deadline is not recalculated when the priority changes, it cannot be before the order existed, null removes it; an unchanged field is no edit', function (): void {
    $due = now()->addDays(3)->utc()->format('Y-m-d\TH:i:s\Z');
    $id = Orders::create($this->a, $this->fx, ['due_at' => $due]);

    expect(patchOrder($this, $id, ['priority' => 'urgent'])->assertOk()->json('data.due_at'))->toBe($due);
    patchOrder($this, $id, ['due_at' => '2020-01-01T00:00:00Z'])->assertStatus(422)->assertJsonPath('errors.due_at.0.code', 'date_before_created');
    expect(patchOrder($this, $id, ['due_at' => null])->assertOk()->json('data.due_at'))->toBeNull();

    // the same value again: not a change, so no event and no refusal even in a status that does not allow the field
    $events = fn () => $this->a->run(fn () => AuditLog::query()->where('entity_type', 'work_order')->count());
    $before = $events();
    patchOrder($this, $id, ['priority' => 'urgent', 'due_at' => null])->assertOk();
    expect($events())->toBe($before);

    $assigned = orderIn($this, 'assigned');
    patchOrder($this, $assigned, ['customer_id' => $this->fx['customer'], 'priority' => 'high'])->assertOk();
});

test('a deadline in the past is accepted on an edit (the order becomes overdue), as long as it is after the creation', function (): void {
    $id = Orders::inStatus($this->a, $this->fx, 'open', null, ['created_at' => now()->subDays(10)]);
    $past = now()->subDays(2)->utc()->format('Y-m-d\TH:i:s\Z');

    $response = patchOrder($this, $id, ['due_at' => $past]);

    expect($response->assertOk()->json('data.is_overdue'))->toBeTrue()->and($response->json('data.due_at'))->toBe($past);
});

test('BR-WO-31: nothing is written on a closed or cancelled order, and the database refuses an UPDATE of one even if the application were wrong', function (): void {
    $id = orderIn($this, 'closed');

    $this->a->run(function () use ($id): void {
        expect(fn () => WorkOrder::query()->whereKey($id)->update(['description' => 'Tentativa de mudar a ordem fechada.']))
            ->toThrow(QueryException::class, 'read only');
    });
});

test('AC-SEC-02-01 (ISO): the order of another company is a 404 for every kind of edit, and nothing changes there', function (): void {
    $fxB = Orders::fixtures($this->b);
    $idB = Orders::create($this->b, $fxB, ['description' => 'Ordem da empresa B, intocável.']);

    foreach ([['description' => 'Tentativa de mudar a ordem da B.'], ['priority' => 'urgent'], ['due_at' => null], ['service_id' => $this->fx['service']], ['customer_id' => $this->fx['customer'], 'address_id' => $this->fx['address']]] as $body) {
        patchOrder($this, $idB, $body)->assertNotFound()->assertJsonPath('code', 'not_found');
    }
    patchOrder($this, (string) Str::uuid(), ['priority' => 'urgent'])->assertNotFound();
    patchOrder($this, 'not-a-uuid', ['priority' => 'urgent'])->assertNotFound();

    $this->b->run(function () use ($idB): void {
        $order = WorkOrder::query()->findOrFail($idB);
        expect($order->description)->toBe('Ordem da empresa B, intocável.')->and($order->priority)->toBe('normal')
            ->and(AuditLog::query()->where('entity_type', 'work_order')->where('event_type', '<>', 'work_order.created')->count())->toBe(0);
    });
});

test('BR-PER-09: the Technician is a 403 on the edition, whatever the order (his own, another one or one that does not exist), and the Owner and the Administrator edit like the Dispatcher', function (): void {
    $id = orderIn($this, 'assigned');
    $technician = SignedIn::as($this, $this->a, 'technician');

    foreach ([$id, (string) Str::uuid()] as $target) {
        $response = patchOrder($this, $target, ['priority' => 'high'], $technician);
        $response->assertForbidden();
        OpenApiContract::assertOperation($response, 'updateWorkOrder', 403);
    }
    foreach (['owner', 'administrator'] as $role) {
        patchOrder($this, $id, ['priority' => 'high'], SignedIn::as($this, $this->a, $role))->assertOk();
    }
});

test('the response of the edition is the detail the editor reads, and the editor is not given what the Technician does not read', function (): void {
    $id = Orders::create($this->a, $this->fx);

    $response = patchOrder($this, $id, ['priority' => 'low']);

    OpenApiContract::assertOperation($response, 'updateWorkOrder', 200);
    expect($response->json('data'))->toHaveKeys(['id', 'number', 'status', 'description', 'contact', 'customer', 'address', 'counts', 'allowed_actions']);
});
