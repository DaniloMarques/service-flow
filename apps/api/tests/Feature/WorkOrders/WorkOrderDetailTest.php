<?php

use App\Modules\Identity\Models\CompanyUser;
use App\Modules\Identity\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Tests\Support\Flow;
use Tests\Support\OpenApiContract;
use Tests\Support\Orders;
use Tests\Support\ResetValkey;
use Tests\Support\SignedIn;
use Tests\Support\Tenants;

// US-WO-04 (AC-WO-04-01, 02), US-SEC-06 (AC-SEC-06-01, 03, 04), US-SCH-01 and US-SEC-01 (AC-SEC-01-01) for `GET /work-orders/{id}`: the detail by
// role, with the exact set of keys the Technician receives, the 404 for the order of another technician or company, and the read only orders.

uses(DatabaseTransactions::class);

beforeEach(function (): void {
    ResetValkey::sessionsAndLimits();
    $this->a = Tenants::create('Empresa A');
    $this->b = Tenants::create('Empresa B');
    $this->fx = Orders::fixtures($this->a);
    $this->disp = SignedIn::as($this, $this->a, 'dispatcher');
    $this->tech1 = Orders::technician($this->a);
    $this->techBrowser = SignedIn::as($this, $this->a, 'technician');
    $other = User::factory()->create();
    $this->a->run(fn () => CompanyUser::query()->create(['user_id' => $other->getKey(), 'role_key' => 'technician']));
    $this->tech2 = Orders::technician($this->a, $other);
});

const DETAIL_KEYS = ['id', 'number', 'status', 'priority', 'customer', 'service', 'technician', 'address', 'scheduled_at', 'estimated_duration_minutes', 'due_at', 'is_overdue',
    'completed_late', 'waiting_reason', 'status_changed_at', 'created_at', 'allowed_actions', 'description', 'source', 'contact', 'asset', 'waiting_note', 'result_summary', 'outcome',
    'first_started_at', 'completed_at', 'closed_at', 'cancelled_at', 'cancellation_reason', 'created_by', 'closed_by', 'cancelled_by', 'reopen_count', 'reschedule_count', 'counts'];

function sortedKeys(array $value): array
{
    $keys = array_keys($value);
    sort($keys);

    return $keys;
}

test('AC-WO-04-01: the Dispatcher reads the whole order: customer, contact, address, equipment, service with its instructions, description, priority, technician, dates and deadline', function (): void {
    $id = Orders::inStatus($this->a, $this->fx, 'scheduled', $this->tech1, ['priority' => 'high', 'due_at' => now()->addDays(2), 'scheduled_at' => now()->addDay()]);

    $response = $this->disp->get("/api/v1/work-orders/$id");

    $response->assertOk();
    OpenApiContract::assertOperation($response, 'getWorkOrder');
    $order = $response->json('data');
    expect(sortedKeys($order))->toBe(sortedKeys(array_flip(DETAIL_KEYS)))
        ->and($order['customer'])->toBe(['id' => $this->fx['customer'], 'name' => 'Condomínio Aurora', 'type' => 'company', 'phone' => '5511988887777'])
        ->and($order['contact']['email'])->toBe('helena@aurora.example.test')->and($order['contact']['role_title'])->toBe('Síndica')
        ->and($order['address']['access_notes'])->toBe('Acesso pela portaria B.')->and($order['address']['postal_code'])->toBe('01001000')
        ->and($order['asset']['serial_number'])->toStartWith('SN-')
        ->and($order['service'])->toBe(['id' => $this->fx['service'], 'name' => 'Limpeza de ar-condicionado', 'description' => 'Higienização completa do split.', 'instructions' => 'Levar bomba de lavagem.'])
        ->and($order['technician']['id'])->toBe($this->tech1)->and($order['status'])->toBe('scheduled')->and($order['priority'])->toBe('high')
        ->and($order['created_by']['name'])->not->toBe('')->and($order['counts'])->toBe(['comments' => 0, 'attachments' => 0, 'materials' => 0])
        ->and($order['closed_by'])->toBeNull()->and($order['cancellation_reason'])->toBeNull();
});

test('AC-SEC-06-04, BR-PER-06: the Technician reads his order with the name, the phone, the contact (without the e-mail), the address and the equipment, and with exactly these keys, never the document, the notes, the e-mail of the customer or a price', function (): void {
    $id = Orders::inStatus($this->a, $this->fx, 'assigned', $this->tech1);

    $response = $this->techBrowser->get("/api/v1/work-orders/$id");

    $response->assertOk();
    OpenApiContract::assertOperation($response, 'getWorkOrder');
    $order = $response->json('data');

    expect(sortedKeys($order))->toBe(sortedKeys(array_flip(DETAIL_KEYS)))
        ->and(sortedKeys($order['customer']))->toBe(['id', 'name', 'phone', 'type'])
        ->and(sortedKeys($order['contact']))->toBe(['id', 'name', 'phone', 'role_title'])
        ->and(sortedKeys($order['address']))->toBe(['access_notes', 'city', 'complement', 'country', 'district', 'id', 'label', 'number', 'postal_code', 'state', 'street'])
        ->and(sortedKeys($order['asset']))->toBe(['asset_type', 'brand', 'id', 'model', 'serial_number'])
        ->and(sortedKeys($order['service']))->toBe(['description', 'id', 'instructions', 'name'])
        ->and(sortedKeys($order['created_by']))->toBe(['id', 'name'])
        // the Technician is offered what he may do with an assigned order of his: start it (nothing else of the workflow, and no edit), comment and attach (no material before the visit starts, no removal of what is not his)
        ->and($order['allowed_actions'])->toBe(['start', 'comment', 'attach']);

    $text = $response->getContent();
    foreach (['document', 'internal_notes', 'Nota interna do cliente', 'helena@aurora.example.test', 'reference_price', 'unit_cost', 'price', 'total', 'company_id'] as $forbidden) {
        expect($text)->not->toContain($forbidden);
    }
    expect(preg_match('/aurora[a-z0-9]{6}@example\.test/', $text))->toBe(0);
    // and the customers are not his to read (AC-SEC-06-04)
    $this->techBrowser->get('/api/v1/customers')->assertForbidden();
    $this->techBrowser->get("/api/v1/customers/{$this->fx['customer']}")->assertForbidden();
});

test('AC-SEC-06-01: the order of another technician, of another company or one that does not exist is the same 404 for the Technician; his own after the reassignment is a 404 too', function (): void {
    $mine = Orders::inStatus($this->a, $this->fx, 'assigned', $this->tech1);
    $theirs = Orders::inStatus($this->a, $this->fx, 'assigned', $this->tech2);
    $open = Orders::create($this->a, $this->fx);
    $fxB = Orders::fixtures($this->b);
    $inB = Orders::create($this->b, $fxB);

    $this->techBrowser->get("/api/v1/work-orders/$mine")->assertOk();
    $notFound = [];
    foreach ([$theirs, $open, $inB, (string) Str::uuid(), 'nope'] as $target) {
        $response = $this->techBrowser->get("/api/v1/work-orders/$target");
        $response->assertNotFound();
        OpenApiContract::assertOperation($response, 'getWorkOrder', 404);
        $notFound[] = [$response->json('code'), $response->json('title'), $response->json('detail')];
    }
    expect(array_unique($notFound, SORT_REGULAR))->toHaveCount(1);

    Flow::reassign($this->a, $mine, $this->tech2);
    $this->techBrowser->get("/api/v1/work-orders/$mine")->assertNotFound();
});

test('AC-SEC-06-03: a closed order stays readable by the technician it still has, and so does a cancelled one, with the reason', function (): void {
    $closed = Orders::inStatus($this->a, $this->fx, 'closed', $this->tech1);
    $cancelled = Orders::inStatus($this->a, $this->fx, 'cancelled', null);

    $response = $this->techBrowser->get("/api/v1/work-orders/$closed");
    $response->assertOk();
    expect($response->json('data.status'))->toBe('closed')->and($response->json('data.allowed_actions'))->toBe([])->and($response->json('data.closed_at'))->not->toBeNull();

    // cancelled and never assigned: the Technician has no relation to it; the office reads the reason
    $this->techBrowser->get("/api/v1/work-orders/$cancelled")->assertNotFound();
    $detail = $this->disp->get("/api/v1/work-orders/$cancelled");
    expect($detail->assertOk()->json('data.cancellation_reason'))->toBe('Cliente desistiu do serviço.')->and($detail->json('data.cancelled_by.id'))->not->toBeNull()
        ->and($detail->json('data.allowed_actions'))->toBe([]);
});

test('AC-SEC-06-01 (cancelled, with the technician it had): the order cancelled after an assignment is still the technician\'s to read, with the reason', function (): void {
    $id = Orders::inStatus($this->a, $this->fx, 'cancelled', $this->tech1);

    $response = $this->techBrowser->get("/api/v1/work-orders/$id");

    $response->assertOk();
    expect($response->json('data.status'))->toBe('cancelled')->and($response->json('data.cancellation_reason'))->toBe('Cliente desistiu do serviço.')->and($response->json('data.technician.id'))->toBe($this->tech1);
});

test('AC-SEC-01-01 and BR-TEN-04: the order of another company is a 404 identical to one that does not exist, for the Owner as well', function (): void {
    $fxB = Orders::fixtures($this->b);
    $inB = Orders::create($this->b, $fxB);
    $owner = SignedIn::as($this, $this->a, 'owner');

    $foreign = $owner->get("/api/v1/work-orders/$inB");
    $unknown = $owner->get('/api/v1/work-orders/'.Str::uuid());

    $foreign->assertNotFound();
    expect(Arr::except($foreign->json(), ['instance', 'request_id']))->toBe(Arr::except($unknown->json(), ['instance', 'request_id']));
});

test('AC-SCH-01-01: the date and the duration of the visit are in the detail in UTC, and the order of the technician says when it is', function (): void {
    $id = Orders::inStatus($this->a, $this->fx, 'scheduled', $this->tech1, ['scheduled_at' => CarbonImmutable::parse('2026-12-23 17:00:00', 'UTC'), 'estimated_duration_minutes' => 90]);

    foreach ([$this->disp, $this->techBrowser] as $browser) {
        $order = $browser->get("/api/v1/work-orders/$id")->json('data');
        expect($order['scheduled_at'])->toBe('2026-12-23T17:00:00Z')->and($order['estimated_duration_minutes'])->toBe(90);
    }
    // the technician of another order does not see this one at all
    $this->techBrowser->get('/api/v1/work-orders/'.Orders::inStatus($this->a, $this->fx, 'scheduled', $this->tech2, ['scheduled_at' => now()->addDay()]))->assertNotFound();
});

test('the order keeps showing the archived service, address, contact, equipment and the customer that was archived after it was closed (BR-SVC-04)', function (): void {
    $id = Orders::inStatus($this->a, $this->fx, 'closed', $this->tech1, ['created_at' => now()->subDays(5)]);
    $owner = SignedIn::as($this, $this->a, 'owner');
    $owner->post('/api/v1/services/'.$this->fx['service'].'/archive')->assertNoContent();
    $owner->post("/api/v1/customers/{$this->fx['customer']}/assets/{$this->fx['asset']}/archive")->assertNoContent();
    $owner->post("/api/v1/customers/{$this->fx['customer']}/addresses/{$this->fx['address']}/archive")->assertNoContent();
    $owner->delete("/api/v1/customers/{$this->fx['customer']}/contacts/{$this->fx['contact']}")->assertNoContent();
    // an archived customer needs no order that blocks it: the closed one does not
    $owner->post("/api/v1/customers/{$this->fx['customer']}/archive")->assertNoContent();

    $order = $this->disp->get("/api/v1/work-orders/$id")->assertOk()->json('data');

    expect($order['service']['name'])->toBe('Limpeza de ar-condicionado')->and($order['asset']['asset_type'])->toBe('Split')->and($order['address']['street'])->toBe('Rua das Flores')
        ->and($order['contact']['name'])->toBe('Helena Prado')->and($order['customer']['name'])->toBe('Condomínio Aurora')
        ->and($this->disp->get('/api/v1/work-orders')->json('data.0.service.name'))->toBe('Limpeza de ar-condicionado');
});

test('the e-mail of the contact is only for who may read customers: the Technician has the contact without it, the office has it', function (): void {
    $id = Orders::inStatus($this->a, $this->fx, 'assigned', $this->tech1);

    expect($this->techBrowser->get("/api/v1/work-orders/$id")->json('data.contact'))->not->toHaveKey('email')
        ->and($this->disp->get("/api/v1/work-orders/$id")->json('data.contact'))->toHaveKey('email');
});
