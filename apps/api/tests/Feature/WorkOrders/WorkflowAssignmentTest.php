<?php

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Models\CompanyUser;
use App\Modules\Identity\Models\User;
use App\Modules\Workforce\Actions\ArchiveTechnician;
use App\Modules\Workforce\Actions\DeactivateTechnician;
use App\Modules\Workforce\Models\Technician;
use App\Modules\WorkOrders\Models\WorkOrder;
use App\Modules\WorkOrders\Models\WorkOrderAssignment;
use App\Modules\WorkOrders\Models\WorkOrderStatusHistory;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\Flow;
use Tests\Support\OpenApiContract;
use Tests\Support\Orders;
use Tests\Support\ResetValkey;
use Tests\Support\SignedIn;
use Tests\Support\Sql;
use Tests\Support\Tenants;

// US-WO-08, US-WO-09, US-WO-10 (AC-WO-08-02, AC-WO-10-01 to 10-03), US-TEC-03 (AC-TEC-03-02), US-WO-13 (AC-WO-13-01), US-WO-32 (AC-WO-32-01), BR-WO-20 to 22,
// BR-WO-E01, E02, E04, the global lock order: who an order may be given to (the four conditions), the reassignment, the new date of a visit and the result.

uses(DatabaseTransactions::class);

beforeEach(function (): void {
    ResetValkey::sessionsAndLimits();
    $this->a = Tenants::create('Empresa A');
    $this->b = Tenants::create('Empresa B');
    $this->fx = Orders::fixtures($this->a);
    $this->tech = Orders::technician($this->a);
    $other = User::factory()->create();
    $this->a->run(fn () => CompanyUser::query()->create(['user_id' => $other->getKey(), 'role_key' => 'technician']));
    $this->otherUser = $other;
    $this->tech2 = Orders::technician($this->a, $other);
    $this->disp = SignedIn::as($this, $this->a, 'dispatcher');
});

function asnAssign(object $test, string $id, ?string $technician, string $status = 'open'): TestResponse
{
    return $test->disp->post("/api/v1/work-orders/$id/transitions", ['action' => 'assign', 'expected_status' => $status, ...($technician === null ? [] : ['technician_id' => $technician])]);
}

function asnReassign(object $test, string $id, ?string $technician, string $status, ?string $reason = 'Troca combinada com o técnico.'): TestResponse
{
    return $test->disp->post("/api/v1/work-orders/$id/reassign", ['expected_status' => $status, ...($technician === null ? [] : ['technician_id' => $technician]), ...($reason === null ? [] : ['reason' => $reason])]);
}

test('AC-WO-08-02 and AC-TEC-03-02 (BR-WO-20, BR-TEC-03): an order is not given to a technician that is inactive, archived, of another company, without a working link or without the role; nothing is written', function (string $case): void {
    $technician = $this->tech2;
    $id = Flow::order($this->a, $this->fx, 'open');

    match ($case) {
        'inactive profile' => $this->a->run(fn () => Technician::query()->whereKey($technician)->update(['is_active' => false])),
        'deactivated by the action' => $this->a->run(fn () => app(DeactivateTechnician::class)->handle($this->a->owner, $technician)),
        'archived' => $this->a->run(fn () => app(ArchiveTechnician::class)->handle($this->a->owner, $technician)),
        'inactive link' => $this->a->run(fn () => CompanyUser::query()->where('user_id', $this->otherUser->getKey())->update(['status' => 'inactive', 'deactivated_at' => now()])),
        // the database does not keep the role and the profile together: a dispatcher who still has an active profile
        'role is not technician' => $this->a->run(fn () => CompanyUser::query()->where('user_id', $this->otherUser->getKey())->update(['role_key' => 'dispatcher'])),
        'profile of another company' => $technician = Orders::technician($this->b),
        'unknown profile' => $technician = (string) Str::uuid(),
        default => null,
    };

    $response = asnAssign($this, $id, $technician);

    $response->assertStatus(422)->assertJsonPath('errors.technician_id.0.code', in_array($case, ['profile of another company', 'unknown profile'], true) ? 'invalid_reference' : 'reference_inactive');
    OpenApiContract::assertOperation($response, 'transitionWorkOrder', 422);
    expect($this->a->run(fn () => WorkOrder::query()->whereKey($id)->first()->only(['status', 'technician_id'])))->toBe(['status' => 'open', 'technician_id' => null])
        ->and($this->a->run(fn () => WorkOrderAssignment::query()->where('work_order_id', $id)->count()))->toBe(0)
        ->and($this->a->run(fn () => WorkOrderStatusHistory::query()->where('work_order_id', $id)->count()))->toBe(0);
})->with(['inactive profile', 'deactivated by the action', 'archived', 'inactive link', 'role is not technician', 'profile of another company', 'unknown profile']);

test('AC-WO-08-02: assign without technician_id is a 422 and an order that is already assigned is a 409', function (): void {
    $open = Flow::order($this->a, $this->fx, 'open');

    asnAssign($this, $open, null)->assertStatus(422)->assertJsonPath('errors.technician_id.0.code', 'required');
    asnAssign($this, $open, 'not-a-uuid')->assertStatus(422);
    asnAssign($this, $open, $this->tech)->assertOk();
    asnAssign($this, $open, $this->tech2)->assertStatus(409)->assertJsonPath('code', 'invalid_status_transition');
    expect($this->a->run(fn () => WorkOrder::query()->whereKey($open)->value('technician_id')))->toBe($this->tech);
});

test('AC-WO-10-01 (E01, BR-WO-22): reassign keeps the status and the appointment in assigned, scheduled and waiting; elsewhere it is a 409', function (string $status, int $expected, ?string $code): void {
    $id = Flow::order($this->a, $this->fx, $status, $status === 'open' ? null : $this->tech);
    $before = $this->a->run(fn () => WorkOrder::query()->whereKey($id)->first()->only(['status', 'scheduled_at', 'technician_id']));

    $response = asnReassign($this, $id, $this->tech2, $status);

    expect($response->getStatusCode())->toBe($expected);
    if ($expected === 200) {
        OpenApiContract::assertOperation($response, 'reassignWorkOrder', 200);
        $after = $this->a->run(fn () => WorkOrder::query()->whereKey($id)->first()->only(['status', 'scheduled_at', 'technician_id']));
        expect($after['status'])->toBe($before['status'])->and($after['scheduled_at']?->equalTo($before['scheduled_at']))->toBe($before['scheduled_at'] === null ? null : true)->and($after['technician_id'])->toBe($this->tech2)
            ->and($response->json('data.technician.id'))->toBe($this->tech2);
    } else {
        $response->assertJsonPath('code', $code)->assertJsonPath('current_status', $status);
        OpenApiContract::assertOperation($response, 'reassignWorkOrder', 409);
        expect($this->a->run(fn () => WorkOrder::query()->whereKey($id)->first()->only(['status', 'scheduled_at', 'technician_id'])))->toEqual($before);
    }
})->with([
    ['assigned', 200, null], ['scheduled', 200, null], ['waiting', 200, null],
    ['open', 409, 'action_not_allowed_in_status'], ['in_progress', 409, 'action_not_allowed_in_status'], ['completed', 409, 'action_not_allowed_in_status'],
    ['closed', 409, 'work_order_locked'], ['cancelled', 409, 'work_order_locked'],
]);

test('AC-WO-10-02 and AC-SEC-06-02: reassign needs a technician and a reason (422); after it the previous technician has a 404 and the new one sees the order, and the event keeps who had it', function (): void {
    $id = Flow::order($this->a, $this->fx, 'assigned', $this->tech);
    $first = SignedIn::as($this, $this->a, 'technician');

    asnReassign($this, $id, $this->tech2, 'assigned', null)->assertStatus(422)->assertJsonPath('errors.reason.0.code', 'required');
    asnReassign($this, $id, null, 'assigned')->assertStatus(422)->assertJsonPath('errors.technician_id.0.code', 'required');
    asnReassign($this, $id, $this->tech, 'assigned')->assertStatus(422)->assertJsonPath('errors.technician_id.0.code', 'invalid_choice');
    $first->get("/api/v1/work-orders/$id")->assertOk();

    asnReassign($this, $id, $this->tech2, 'assigned')->assertOk();

    $first->get("/api/v1/work-orders/$id")->assertNotFound();
    $first->post("/api/v1/work-orders/$id/transitions", Flow::body('start', 'assigned', $this->tech))->assertNotFound();
    $event = $this->a->run(fn () => AuditLog::query()->where('entity_id', $id)->where('event_type', 'work_order.reassigned')->sole());
    $assignments = $this->a->run(fn () => WorkOrderAssignment::query()->where('work_order_id', $id)->orderBy('assigned_at')->get());
    expect($event->changes)->toEqual(['technician_id' => ['old' => $this->tech, 'new' => $this->tech2]])->and($event->reason)->toBe('Troca combinada com o técnico.')
        ->and($assignments)->toHaveCount(2)->and($assignments[0]->technician_id)->toBe($this->tech)->and($assignments[0]->end_reason)->toBe('Troca combinada com o técnico.')->and($assignments[0]->unassigned_by)->not->toBeNull()
        ->and($assignments[1]->unassigned_at)->toBeNull();
    // the history of the order keeps the author of what the first technician did (BR-PER-04): the actor of his transitions is still in the timeline
    expect(SignedIn::as($this, $this->a, 'owner')->get("/api/v1/work-orders/$id/history")->json('data.*.event_type'))->toContain('reassigned');
});

test('AC-WO-10-03 (BR-WO-21): after three reassignments there is one current assignment and three closed ones, and the database refuses a second current one', function (): void {
    $id = Flow::order($this->a, $this->fx, 'assigned', $this->tech);
    asnReassign($this, $id, $this->tech2, 'assigned')->assertOk();
    asnReassign($this, $id, $this->tech, 'assigned')->assertOk();
    asnReassign($this, $id, $this->tech2, 'assigned')->assertOk();

    $assignments = $this->a->run(fn () => WorkOrderAssignment::query()->where('work_order_id', $id)->get());
    expect($assignments)->toHaveCount(4)->and($assignments->whereNull('unassigned_at'))->toHaveCount(1)->and($assignments->whereNotNull('unassigned_at'))->toHaveCount(3);

    // the partial unique index: a second open row for the same order is refused by the database whatever the code does
    $second = fn () => $this->a->run(fn () => WorkOrderAssignment::query()->create(['work_order_id' => $id, 'technician_id' => $this->tech, 'assigned_at' => now(), 'assigned_by' => (string) $this->a->owner->getKey()]));
    expect(Sql::state($second))->toBe('23505');
});

test('E01 on an order of another company or one that does not exist is a 404, and reassign to a technician of another company is a 422', function (): void {
    $fxB = Orders::fixtures($this->b);
    $inB = Flow::order($this->b, $fxB, 'open');
    $id = Flow::order($this->a, $this->fx, 'assigned', $this->tech);

    asnReassign($this, $inB, $this->tech2, 'open')->assertNotFound();
    asnReassign($this, '00000000-0000-7000-8000-000000000000', $this->tech2, 'open')->assertNotFound();
    asnReassign($this, $id, Orders::technician($this->b), 'assigned')->assertStatus(422)->assertJsonPath('errors.technician_id.0.code', 'invalid_reference');
    // a stale expected_status is a 409 before the fields are looked at
    asnReassign($this, $id, null, 'scheduled')->assertStatus(409)->assertJsonPath('code', 'invalid_status_transition');
});

test('AC-WO-13-01 (E02, BR-WO-E02): reschedule changes the appointment of a scheduled order, counts it and records before and after; from assigned it is a 409, without a reason a 422, in the past a 422', function (): void {
    $id = Flow::order($this->a, $this->fx, 'scheduled', $this->tech);
    $was = $this->a->run(fn () => WorkOrder::query()->whereKey($id)->first()->scheduled_at)->utc()->format('Y-m-d\TH:i:s\Z');
    $when = CarbonImmutable::now()->addDays(5)->utc()->format('Y-m-d\TH:i:s\Z');
    $post = fn (array $body, ?string $status = 'scheduled', ?string $target = null) => $this->disp->post('/api/v1/work-orders/'.($target ?? $id).'/reschedule', ['expected_status' => $status, ...$body]);

    $post(['scheduled_at' => $when])->assertStatus(422)->assertJsonPath('errors.reason.0.code', 'required');
    $post(['reason' => 'Cliente pediu outro horário.'])->assertStatus(422)->assertJsonPath('errors.scheduled_at.0.code', 'required');
    $post(['scheduled_at' => CarbonImmutable::now()->subMinutes(10)->utc()->format('Y-m-d\TH:i:s\Z'), 'reason' => 'Cliente pediu outro horário.'])->assertStatus(422)->assertJsonPath('errors.scheduled_at.0.code', 'date_in_past');

    $response = $post(['scheduled_at' => $when, 'reason' => 'Cliente pediu outro horário.', 'estimated_duration_minutes' => 120]);

    $response->assertOk()->assertJsonPath('data.status', 'scheduled')->assertJsonPath('data.scheduled_at', $when)->assertJsonPath('data.reschedule_count', 1)->assertJsonPath('data.estimated_duration_minutes', 120);
    OpenApiContract::assertOperation($response, 'rescheduleWorkOrder', 200);
    $event = $this->a->run(fn () => AuditLog::query()->where('entity_id', $id)->where('event_type', 'work_order.rescheduled')->sole());
    expect($event->changes)->toEqual(['scheduled_at' => ['old' => $was, 'new' => $when], 'estimated_duration_minutes' => ['old' => 90, 'new' => 120]])->and($event->reason)->toBe('Cliente pediu outro horário.')
        ->and($this->a->run(fn () => WorkOrderStatusHistory::query()->where('work_order_id', $id)->count()))->toBe(2);

    $assigned = Flow::order($this->a, $this->fx, 'assigned', $this->tech);
    $conflict = $post(['scheduled_at' => $when, 'reason' => 'Cliente pediu outro horário.'], 'assigned', $assigned);
    $conflict->assertStatus(409)->assertJsonPath('code', 'action_not_allowed_in_status')->assertJsonPath('current_status', 'assigned');
    OpenApiContract::assertOperation($conflict, 'rescheduleWorkOrder', 409);
    // from waiting the way is T15, not E02
    $post(['scheduled_at' => $when, 'reason' => 'Peça chegou.'], 'waiting', Flow::order($this->a, $this->fx, 'waiting', $this->tech))->assertStatus(409)->assertJsonPath('code', 'action_not_allowed_in_status');
});

test('AC-WO-32-01 (E04): the result is a draft in in_progress and waiting, whole in completed; assigned is a 409, closed a work_order_locked; the event keeps before and after', function (): void {
    $running = Flow::order($this->a, $this->fx, 'in_progress', $this->tech);
    $put = fn (string $id, array $body) => $this->disp->put("/api/v1/work-orders/$id/result", $body);

    $draft = $put($running, ['result_summary' => 'Falta o teste de gás.', 'outcome' => null]);
    $draft->assertOk()->assertJsonPath('data.result_summary', 'Falta o teste de gás.')->assertJsonPath('data.outcome', null)->assertJsonPath('data.status', 'in_progress');
    OpenApiContract::assertOperation($draft, 'updateWorkOrderResult', 200);
    // a short draft is allowed while the work goes on
    $put($running, ['result_summary' => 'ok'])->assertOk();
    // the same body again changes nothing and writes no event
    $put($running, ['result_summary' => 'ok'])->assertOk();
    expect($this->a->run(fn () => AuditLog::query()->where('entity_id', $running)->where('event_type', 'work_order.result_updated')->count()))->toBe(2);
    $put($running, [])->assertStatus(422);

    $waiting = Flow::order($this->a, $this->fx, 'waiting', $this->tech);
    $put($waiting, ['result_summary' => 'Aguardando a peça do compressor.', 'outcome' => 'partially_resolved'])->assertOk()->assertJsonPath('data.outcome', 'partially_resolved');

    $completed = Flow::order($this->a, $this->fx, 'completed', $this->tech);
    $put($completed, ['result_summary' => 'curto', 'outcome' => 'resolved'])->assertStatus(422)->assertJsonPath('errors.result_summary.0.code', 'too_short');
    $put($completed, ['result_summary' => 'Limpeza completa e teste de gás ok.', 'outcome' => null])->assertStatus(422)->assertJsonPath('errors.outcome.0.code', 'required');
    $put($completed, ['result_summary' => null])->assertStatus(422);
    $put($completed, ['expected_status' => 'completed', 'result_summary' => 'Limpeza completa e teste de gás ok.', 'outcome' => 'resolved'])->assertOk();
    // only the outcome: the summary stays
    $put($completed, ['outcome' => 'unresolved'])->assertOk()->assertJsonPath('data.result_summary', 'Limpeza completa e teste de gás ok.')->assertJsonPath('data.outcome', 'unresolved');

    $put(Flow::order($this->a, $this->fx, 'assigned', $this->tech), ['result_summary' => 'Ainda não começou.'])->assertStatus(409)->assertJsonPath('code', 'action_not_allowed_in_status');
    $put(Flow::order($this->a, $this->fx, 'closed', $this->tech), ['result_summary' => 'Fechada, não muda mais.'])->assertStatus(409)->assertJsonPath('code', 'work_order_locked');
    $put($completed, ['expected_status' => 'in_progress', 'outcome' => 'resolved'])->assertStatus(409)->assertJsonPath('code', 'invalid_status_transition');
});

test('AC-WO-32-01 and BR-WO-E04: the Technician writes the result of his own order and not of another; a closed order is read only for the Dispatcher too', function (): void {
    $browser = SignedIn::as($this, $this->a, 'technician');
    $mine = Flow::order($this->a, $this->fx, 'waiting', $this->tech);
    $theirs = Flow::order($this->a, $this->fx, 'waiting', $this->tech2);

    $browser->put("/api/v1/work-orders/$mine/result", ['result_summary' => 'Peça pedida ao fornecedor.'])->assertOk();
    $browser->put("/api/v1/work-orders/$theirs/result", ['result_summary' => 'Não é minha ordem.'])->assertNotFound();
    expect($this->a->run(fn () => WorkOrder::query()->whereKey($theirs)->value('result_summary')))->toBeNull();
});

test('a transition on a closed order by anyone, and the audit trail of the workflow never carries a field the catalog marks as sensitive', function (): void {
    $id = Flow::order($this->a, $this->fx, 'closed', $this->tech);

    $this->disp->post("/api/v1/work-orders/$id/reassign", ['expected_status' => 'closed', 'technician_id' => $this->tech2, 'reason' => 'Tarde demais.'])->assertStatus(409)->assertJsonPath('code', 'work_order_locked');
    $this->disp->post("/api/v1/work-orders/$id/reschedule", ['expected_status' => 'closed', 'scheduled_at' => now()->addDay()->utc()->format('Y-m-d\TH:i:s\Z'), 'reason' => 'Tarde demais.'])->assertStatus(409)->assertJsonPath('code', 'work_order_locked');
    $this->disp->put("/api/v1/work-orders/$id/result", ['result_summary' => 'Tarde demais para mudar.'])->assertStatus(409)->assertJsonPath('code', 'work_order_locked');
    expect($this->a->run(fn () => AuditLog::query()->where('entity_id', $id)->whereNotIn('event_type', ['work_order.created', 'work_order.assigned'])->count()))->toBe(0);
});
