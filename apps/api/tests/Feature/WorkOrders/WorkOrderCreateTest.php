<?php

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Tenancy\TenantContext;
use App\Modules\WorkOrders\Models\WorkOrder;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\OpenApiContract;
use Tests\Support\Orders;
use Tests\Support\ResetValkey;
use Tests\Support\SignedIn;
use Tests\Support\Tenants;

// US-WO-01 and US-WO-07 (AC-WO-01-01 to 07, AC-WO-07-03), US-SEC-03 and US-SEC-11 for the orders: the creation of an order with the real
// numbering, the real idempotency key and the real references, over HTTP. The numbering under concurrency is in the concurrency tests
// (`Concurrency/CounterAndIdempotencyTest`, on the same table).

uses(DatabaseTransactions::class);

beforeEach(function (): void {
    ResetValkey::sessionsAndLimits();
    $this->a = Tenants::create('Empresa A');
    $this->b = Tenants::create('Empresa B');
    $this->fx = Orders::fixtures($this->a);
    $this->fxB = Orders::fixtures($this->b);
    $this->disp = SignedIn::as($this, $this->a, 'dispatcher');
});

function createOrder(object $test, array $overrides = [], ?string $key = null, ?object $as = null): TestResponse
{
    return ($as ?? $test->disp)->post('/api/v1/work-orders', Orders::body($test->fx, $overrides), ['Idempotency-Key' => $key ?? (string) Str::uuid()]);
}

function workOrderCount(object $test, object $tenant): int
{
    return $tenant->run(fn () => WorkOrder::query()->count());
}

test('AC-WO-01-01: the Dispatcher creates an order: it is open, numbered OS-YYYY-NNNNNN, with the main contact and the duration of the service, and the event is recorded', function (): void {
    $response = createOrder($this, ['priority' => 'high', 'description' => 'Split da recepção não gela', 'asset_id' => $this->fx['asset']]);

    $response->assertCreated();
    OpenApiContract::assertOperation($response, 'createWorkOrder', 201);
    $order = $response->json('data');
    $year = now('America/Sao_Paulo')->format('Y');

    expect($order['status'])->toBe('open')
        ->and($order['number'])->toBe("OS-$year-000001")
        ->and($order['priority'])->toBe('high')
        ->and($order['technician'])->toBeNull()
        ->and($order['scheduled_at'])->toBeNull()
        ->and($order['contact']['id'])->toBe($this->fx['contact'])
        ->and($order['asset']['id'])->toBe($this->fx['asset'])
        ->and($order['estimated_duration_minutes'])->toBe(90)
        ->and($order['source'])->toBe('staff')
        ->and($order['customer']['name'])->toBe('Condomínio Aurora')
        ->and($order['service']['instructions'])->toBe('Levar bomba de lavagem.')
        ->and($order['allowed_actions'])->toBe(['assign', 'cancel', 'edit', 'comment', 'attach', 'manage_attachments'])
        ->and($order['created_by']['id'])->toBe((string) $this->a->members['dispatcher']->getKey())
        ->and($response->headers->get('Location'))->toBe('/api/v1/work-orders/'.$order['id']);

    $this->a->run(function () use ($order): void {
        $event = AuditLog::query()->where('event_type', 'work_order.created')->sole();
        expect((string) $event->entity_id)->toBe($order['id'])
            ->and($event->changes['status'])->toEqual(['old' => null, 'new' => 'open'])
            ->and($event->actor_user_id)->toBe((string) $this->a->members['dispatcher']->getKey());
    });

    // the second order of the company is the next number, and the other company counts on its own
    expect(createOrder($this)->json('data.number'))->toBe("OS-$year-000002");
    expect(createOrder($this, [], null, SignedIn::as($this, $this->b, 'dispatcher'))->assertStatus(422)->json('errors.customer_id.0.code'))->toBe('invalid_reference');
});

test('BR-SVC-05: the duration is the one of the service at the moment of the creation, can be set at creation, and a later change of the catalog does not touch the order', function (): void {
    $owner = SignedIn::as($this, $this->a, 'owner');
    $id = createOrder($this)->json('data.id');
    $explicit = createOrder($this, ['estimated_duration_minutes' => 30])->json('data.estimated_duration_minutes');

    $owner->patch('/api/v1/services/'.$this->fx['service'], ['estimated_duration_minutes' => 240])->assertOk();

    $order = $owner->get("/api/v1/work-orders/$id")->json('data');
    expect($order['estimated_duration_minutes'])->toBe(90)->and($explicit)->toBe(30)
        // a new order after the change gets the new duration
        ->and(createOrder($this)->json('data.estimated_duration_minutes'))->toBe(240);
});

test('AC-WO-01-02: each invalid creation is a 422 on its field and no order is created', function (string $situation, array $overrides, string $field, string $code): void {
    $owner = SignedIn::as($this, $this->a, 'owner');
    match ($situation) {
        'archived customer' => $owner->post("/api/v1/customers/{$this->fx['customer']}/archive")->assertNoContent(),
        'inactive service' => $owner->patch('/api/v1/services/'.$this->fx['service'], ['is_active' => false])->assertOk(),
        'archived service' => $owner->post('/api/v1/services/'.$this->fx['service'].'/archive')->assertNoContent(),
        'archived address' => $owner->post("/api/v1/customers/{$this->fx['customer']}/addresses/{$this->fx['address']}/archive")->assertNoContent(),
        'archived contact' => $owner->delete("/api/v1/customers/{$this->fx['customer']}/contacts/{$this->fx['contact']}")->assertNoContent(),
        'archived asset' => $owner->post("/api/v1/customers/{$this->fx['customer']}/assets/{$this->fx['asset']}/archive")->assertNoContent(),
        'asset of another customer' => $overrides['asset_id'] = Orders::fixtures($this->a, ' 2')['asset'],
        'address of another customer' => $overrides['address_id'] = Orders::fixtures($this->a, ' 3')['address'],
        'contact of another customer' => $overrides['contact_id'] = Orders::fixtures($this->a, ' 4')['contact'],
        default => null,
    };
    if ($situation === 'archived contact') {
        $overrides['contact_id'] = $this->fx['contact'];
    }
    if ($situation === 'archived asset') {
        $overrides['asset_id'] = $this->fx['asset'];
    }

    $response = createOrder($this, $overrides);

    $response->assertStatus(422);
    OpenApiContract::assertOperation($response, 'createWorkOrder', 422);
    expect($response->json("errors.$field.0.code"))->toBe($code)
        ->and(workOrderCount($this, $this->a))->toBe(0);
})->with([
    'without a service' => ['without a service', ['service_id' => null], 'service_id', 'required'],
    'a description of 9 characters' => ['short description', ['description' => 'Nove nove'], 'description', 'too_short'],
    'a description of 5001 characters' => ['long description', ['description' => str_repeat('a', 5001)], 'description', 'too_long'],
    'a description with a NUL byte' => ['nul', ['description' => "Problema\u{0000} grave"], 'description', 'invalid_format'],
    'a priority that is not on the scale' => ['priority', ['priority' => 'critical'], 'priority', 'invalid_choice'],
    'a deadline before the creation' => ['past deadline', ['due_at' => '2020-01-01T00:00:00Z'], 'due_at', 'date_before_created'],
    'a deadline that is not an instant' => ['bad deadline', ['due_at' => 'amanhã'], 'due_at', 'invalid_format'],
    'a deadline without a time zone' => ['bad deadline 2', ['due_at' => '2030-01-01T10:00:00'], 'due_at', 'invalid_format'],
    'an impossible date' => ['impossible date', ['due_at' => '2030-02-30T10:00:00Z'], 'due_at', 'invalid_format'],
    'a duration of 4 minutes' => ['duration', ['estimated_duration_minutes' => 4], 'estimated_duration_minutes', 'out_of_range'],
    'an archived customer' => ['archived customer', [], 'customer_id', 'reference_inactive'],
    'an inactive service' => ['inactive service', [], 'service_id', 'reference_inactive'],
    'an archived service' => ['archived service', [], 'service_id', 'reference_inactive'],
    'an archived address' => ['archived address', [], 'address_id', 'invalid_reference'],
    'an archived contact' => ['archived contact', [], 'contact_id', 'invalid_reference'],
    'an archived piece of equipment' => ['archived asset', [], 'asset_id', 'invalid_reference'],
    'equipment of another customer' => ['asset of another customer', [], 'asset_id', 'invalid_reference'],
    'an address of another customer' => ['address of another customer', [], 'address_id', 'invalid_reference'],
    'a contact of another customer' => ['contact of another customer', [], 'contact_id', 'invalid_reference'],
]);

test('every reference that cannot be used is reported at once, so the form shows them together: the archived customer, the inactive service and a deadline in the past', function (): void {
    $owner = SignedIn::as($this, $this->a, 'owner');
    $owner->post("/api/v1/customers/{$this->fx['customer']}/archive")->assertNoContent();
    $owner->patch('/api/v1/services/'.$this->fx['service'], ['is_active' => false])->assertOk();

    $response = createOrder($this, ['due_at' => '2020-01-01T00:00:00Z']);

    $response->assertStatus(422);
    expect($response->json('errors.customer_id.0.code'))->toBe('reference_inactive')
        ->and($response->json('errors.service_id.0.code'))->toBe('reference_inactive')
        ->and($response->json('errors.due_at.0.code'))->toBe('date_before_created')
        // the address is not blamed: with no customer to look in there is nothing to say about it
        ->and($response->json('errors.address_id'))->toBeNull()
        ->and(workOrderCount($this, $this->a))->toBe(0);
});

test('BR-WO-01: the technician, the date of the visit and every field of the system are refused (field_not_allowed), so the order is always open', function (): void {
    foreach (['technician_id' => (string) Str::uuid(), 'scheduled_at' => '2030-01-01T10:00:00Z', 'status' => 'closed', 'number' => 'OS-1', 'company_id' => (string) $this->b->id(), 'created_by' => (string) Str::uuid(), 'source' => 'portal', 'id' => (string) Str::uuid()] as $field => $value) {
        $response = createOrder($this, [$field => $value]);
        $response->assertStatus(422);
        expect($response->json("errors.$field.0.code"))->toBe('field_not_allowed', $field);
    }

    expect(workOrderCount($this, $this->a))->toBe(0);
});

test('AC-SEC-03-02: a reference of another company is a 422 invalid_reference and no order is created in either company', function (string $field, string $fixture): void {
    $response = createOrder($this, [$field => $this->fxB[$fixture]]);

    $response->assertStatus(422);
    expect($response->json("errors.$field.0.code"))->toBe('invalid_reference')
        ->and(workOrderCount($this, $this->a))->toBe(0)->and(workOrderCount($this, $this->b))->toBe(0);
})->with([['customer_id', 'customer'], ['address_id', 'address'], ['asset_id', 'asset'], ['service_id', 'service'], ['contact_id', 'contact']]);

test('AC-SEC-03-01: a company_id of another company is refused and nothing is created; a technician of another company is refused as a field of the system', function (): void {
    createOrder($this, ['company_id' => (string) $this->b->id()])->assertStatus(422)->assertJsonPath('errors.company_id.0.code', 'field_not_allowed');
    createOrder($this, ['technician_id' => (string) $this->b->id()])->assertStatus(422)->assertJsonPath('errors.technician_id.0.code', 'field_not_allowed');
    expect(workOrderCount($this, $this->a))->toBe(0)->and(workOrderCount($this, $this->b))->toBe(0);
});

test('AC-WO-01-06: whoever has no work_orders.create is a 403 (the Technician) and no order is created', function (): void {
    $technician = SignedIn::as($this, $this->a, 'technician');

    $response = createOrder($this, [], null, $technician);

    $response->assertForbidden();
    OpenApiContract::assertOperation($response, 'createWorkOrder', 403);
    expect(workOrderCount($this, $this->a))->toBe(0);
    foreach (['owner', 'administrator'] as $role) {
        createOrder($this, [], null, SignedIn::as($this, $this->a, $role))->assertCreated();
    }
});

test('AC-WO-01-05: the Idempotency-Key is required; the same key and body answers with the first order (Idempotency-Replayed), and only one is made', function (): void {
    $missing = $this->disp->post('/api/v1/work-orders', Orders::body($this->fx));
    $missing->assertStatus(422)->assertJsonPath('code', 'idempotency_key_required');
    OpenApiContract::assertOperation($missing, 'createWorkOrder', 422);
    expect(workOrderCount($this, $this->a))->toBe(0);

    $first = createOrder($this, ['priority' => 'urgent'], 'key-one');
    $again = createOrder($this, ['priority' => 'urgent'], 'key-one');

    $first->assertCreated();
    expect($first->headers->has('Idempotency-Replayed'))->toBeFalse();
    $again->assertCreated()->assertHeader('Idempotency-Replayed', 'true');
    OpenApiContract::assertOperation($again, 'createWorkOrder', 201);
    // the body is kept as jsonb, which does not keep the order of the keys: the same content, not the same bytes
    expect($again->json())->toEqual($first->json())
        ->and($again->headers->get('Location'))->toBe($first->headers->get('Location'))
        ->and(workOrderCount($this, $this->a))->toBe(1);
});

test('AC-WO-01-07: the same key with another body is a 422 and nothing new; the key of another user of the company, or of another company, is another key', function (): void {
    $first = createOrder($this, [], 'shared-key');
    $other = createOrder($this, ['description' => 'Outro problema bem diferente'], 'shared-key');

    $other->assertStatus(422)->assertJsonPath('code', 'idempotency_key_reuse');
    OpenApiContract::assertOperation($other, 'createWorkOrder', 422);
    expect(workOrderCount($this, $this->a))->toBe(1);

    // another user of the same company: a new key, a second order, never the first one
    $owner = SignedIn::as($this, $this->a, 'owner');
    $byOwner = createOrder($this, [], 'shared-key', $owner)->assertCreated();
    expect($byOwner->headers->has('Idempotency-Replayed'))->toBeFalse()->and($byOwner->json('data.id'))->not->toBe($first->json('data.id'));

    // the other company: the same key is its own, and the order of A is never returned
    $dispB = SignedIn::as($this, $this->b, 'dispatcher');
    $inB = $dispB->post('/api/v1/work-orders', Orders::body($this->fxB), ['Idempotency-Key' => 'shared-key'])->assertCreated();
    expect($inB->json('data.id'))->not->toBe($first->json('data.id'))->and($inB->json('data.number'))->toEndWith('000001');
    expect(workOrderCount($this, $this->a))->toBe(2)->and(workOrderCount($this, $this->b))->toBe(1);
});

test('US-SEC-12 and BR-WO-04: the body kept for 24 hours has nothing that the creator may not read: no document, no internal notes, no e-mail of the customer, no price', function (): void {
    $id = createOrder($this, ['asset_id' => $this->fx['asset']], 'k-body')->json('data.id');

    $stored = $this->a->run(fn () => DB::selectOne('select response_body, resource_type, resource_id from idempotency_keys where key = ?', ['k-body']));
    $text = (string) $stored->response_body;

    expect($stored->resource_type)->toBe('work_order')->and($stored->resource_id)->toBe($id)
        ->and($text)->not->toContain('internal_notes')->not->toContain('Nota interna')->not->toContain('document')->not->toContain('reference_price')
        ->and($text)->not->toContain('company_id')->and(preg_match('/aurora[a-z0-9]{6}@example\.test/', $text))->toBe(0);
    // the one personal datum: the contact of the order, who is part of what the creator sees
    expect(json_decode($text, true)['data']['contact']['email'])->toBe('helena@aurora.example.test');
});

test('AC-WO-01-03: the status, the number and every field of the system are never taken from the client; the order is made as the actor and in the company of the session', function (): void {
    $id = createOrder($this)->json('data.id');

    $this->a->run(function () use ($id): void {
        $order = WorkOrder::query()->findOrFail($id);
        expect($order->status)->toBe('open')->and($order->source)->toBe('staff')->and($order->technician_id)->toBeNull()
            ->and($order->created_by)->toBe((string) $this->a->members['dispatcher']->getKey())
            ->and($order->company_id)->toBe($this->a->id());
    });
});

test('AC-WO-07-03: a manual deadline is kept as given, never calculated from the priority; an order with no deadline has none', function (): void {
    $due = now()->addDays(3)->utc()->format('Y-m-d\TH:i:s\Z');

    $withDue = createOrder($this, ['priority' => 'urgent', 'due_at' => $due])->json('data');
    $without = createOrder($this, ['priority' => 'urgent'])->json('data');

    expect($withDue['due_at'])->toBe($due)->and($withDue['is_overdue'])->toBeFalse()->and($without['due_at'])->toBeNull()->and($without['is_overdue'])->toBeFalse();
    // a deadline with an offset is stored as the same instant
    expect(createOrder($this, ['due_at' => now()->addDays(2)->utc()->setTime(15, 0)->format('Y-m-d\TH:i:sP')])->json('data.due_at'))->toEndWith(':00:00Z');
});

test('a creation that fails after the key was written leaves nothing: no order, no key, no number used, and the retry gets the same number', function (): void {
    createOrder($this, ['service_id' => (string) Str::uuid()], 'k-fail')->assertStatus(422);

    $this->a->run(function (): void {
        expect(WorkOrder::query()->count())->toBe(0)
            ->and(DB::selectOne("select count(*) c from idempotency_keys where key = 'k-fail'")->c)->toBe(0)
            ->and((int) (DB::selectOne("select coalesce(max(last_value), 0) v from company_counters where name = 'work_order'")->v))->toBe(0);
    });
    expect(createOrder($this, [], 'k-fail')->assertCreated()->json('data.number'))->toEndWith('000001');
});

test('the year of the number is the one of the creation in the time zone of the company, and the counter does not start over with the year', function (): void {
    // 2026-12-31 10:30 UTC is already 2027-01-01 in Kiritimati (UTC+14) and still 2026-12-30 in Pago Pago (UTC-11)
    $this->travelTo(CarbonImmutable::parse('2026-12-31 10:30:00', 'UTC'));
    $this->a->run(fn () => DB::update("update companies set timezone = 'Pacific/Kiritimati' where id = ?", [$this->a->id()]));
    $first = $this->a->run(fn () => WorkOrder::query()->findOrFail(Orders::create($this->a, $this->fx))->number);
    $this->a->run(fn () => DB::update("update companies set timezone = 'Pacific/Pago_Pago' where id = ?", [$this->a->id()]));
    $second = $this->a->run(fn () => WorkOrder::query()->findOrFail(Orders::create($this->a, $this->fx))->number);

    expect($first)->toBe('OS-2027-000001')->and($second)->toBe('OS-2026-000002');
    $this->travelBack();
});

test('the order of locks of the creation: the customer is locked in shared mode and the service too, so the rows are not changed by others until it commits', function (): void {
    // The proof by real processes is in Concurrency/OrderCreationRaceTest; here, the plain fact that the creation reads both rows with FOR SHARE
    $statements = [];
    DB::listen(function ($query) use (&$statements): void {
        $statements[] = $query->sql;
    });
    createOrder($this)->assertCreated();

    $locks = array_values(array_filter($statements, fn (string $sql): bool => str_contains($sql, 'for share')));
    expect($locks)->toHaveCount(2)
        ->and($locks[0])->toContain('"customers"')->and($locks[1])->toContain('"services"');
});

test('the audit event of the creation has no document, e-mail, phone or notes, and the company is the one of the session', function (): void {
    createOrder($this, ['description' => 'Cliente pediu contato pelo telefone 11 98888-7777'])->assertCreated();

    $this->a->run(function (): void {
        $event = AuditLog::query()->where('event_type', 'work_order.created')->sole();
        $json = json_encode($event->changes);
        expect($json)->not->toContain('description')->not->toContain('98888')->not->toContain('internal_notes')
            ->and(app(TenantContext::class)->id())->toBe($event->company_id);
    });
});
