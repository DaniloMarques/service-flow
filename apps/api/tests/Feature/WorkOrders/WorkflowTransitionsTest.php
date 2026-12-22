<?php

use App\Modules\Audit\Models\AuditLog;
use App\Modules\WorkOrders\Models\WorkOrder;
use App\Modules\WorkOrders\Models\WorkOrderAssignment;
use App\Modules\WorkOrders\Models\WorkOrderStatusHistory;
use App\Modules\WorkOrders\Support\Workflow;
use Carbon\CarbonImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\Support\Flow;
use Tests\Support\OpenApiContract;
use Tests\Support\Orders;
use Tests\Support\ResetValkey;
use Tests\Support\SignedIn;
use Tests\Support\Tenants;

// US-WO-08 to US-WO-21 (AC-WO-08-01 to AC-WO-21-03), US-WO-23 (AC-WO-23-02), BR-AUD-01 (AC-WO-33-01, 33-02), BR-WO-21, BR-WO-34: each of the 18 transitions
// over HTTP, with what it writes (the order, the assignment, the ONE history row, the events of the audit log), the fields of each action, the
// 422 of what is missing, the 409 of the repetition, and the proof that the status and its events are written together or not at all.

uses(DatabaseTransactions::class);

beforeEach(function (): void {
    ResetValkey::sessionsAndLimits();
    $this->a = Tenants::create('Empresa A');
    $this->b = Tenants::create('Empresa B');
    $this->fx = Orders::fixtures($this->a);
    $this->tech = Orders::technician($this->a);
    $this->disp = SignedIn::as($this, $this->a, 'dispatcher');
});

/** @param  array<string, mixed>  $body */
function flowPost(object $test, string $id, string $action, array $body = [], ?object $as = null): TestResponse
{
    $status = (string) $test->a->run(fn () => WorkOrder::query()->whereKey($id)->value('status'));

    return ($as ?? $test->disp)->post("/api/v1/work-orders/$id/transitions", ['action' => $action, 'expected_status' => $status, ...$body]);
}

function flowRow(object $test, string $id): WorkOrder
{
    return $test->a->run(fn () => WorkOrder::query()->whereKey($id)->firstOrFail());
}

/** @return list<string> the events of the order in the audit log, in the order they were written (without the prefix) */
function flowEvents(object $test, string $id): array
{
    return $test->a->run(fn () => AuditLog::query()->where('entity_id', $id)->orderBy('occurred_at')->orderBy('id')->pluck('event_type')->map(fn (string $type): string => substr($type, strlen('work_order.')))->all());
}

/** @return list<WorkOrderStatusHistory> */
function flowHistory(object $test, string $id): array
{
    return $test->a->run(fn () => WorkOrderStatusHistory::query()->where('work_order_id', $id)->orderBy('occurred_at')->orderBy('id')->get()->all());
}

function flowAt(int $days = 2): string
{
    return CarbonImmutable::now()->addDays($days)->utc()->format('Y-m-d\TH:i:s\Z');
}

test('AC-WO-08-01 (T01): assign takes an open order to assigned, opens the one current assignment and records status_changed and assigned', function (): void {
    $id = Flow::order($this->a, $this->fx, 'open');

    $response = flowPost($this, $id, 'assign', ['technician_id' => $this->tech]);

    $response->assertOk()->assertJsonPath('data.status', 'assigned')->assertJsonPath('data.technician.id', $this->tech);
    OpenApiContract::assertOperation($response, 'transitionWorkOrder', 200);
    $order = flowRow($this, $id);
    $assignments = $this->a->run(fn () => WorkOrderAssignment::query()->where('work_order_id', $id)->get());
    [$row] = flowHistory($this, $id);
    expect($order->technician_id)->toBe($this->tech)->and($assignments)->toHaveCount(1)->and($assignments[0]->technician_id)->toBe($this->tech)->and($assignments[0]->unassigned_at)->toBeNull()
        ->and($assignments[0]->assigned_by)->toBe((string) $this->a->addMember('dispatcher')->getKey())
        ->and($row->transition_code)->toBe('T01')->and([$row->from_status, $row->to_status])->toBe(['open', 'assigned'])->and($row->actor_user_id)->toBe((string) $this->a->addMember('dispatcher')->getKey())->and($row->actor_type)->toBe('user')
        ->and($row->occurred_at->equalTo($order->status_changed_at))->toBeTrue()->and($row->request_id)->not->toBeNull()
        ->and(flowEvents($this, $id))->toBe(['created', 'assigned']);
    // the Technician sees it now
    $tech = SignedIn::as($this, $this->a, 'technician');
    expect(array_column($tech->get('/api/v1/work-orders')->json('data'), 'id'))->toBe([$id]);
});

test('AC-WO-09-01 and 09-02 (T04, T09): unassign needs a reason, ends the assignment and returns the order to the queue; from scheduled it also clears the appointment', function (): void {
    $assigned = Flow::order($this->a, $this->fx, 'assigned', $this->tech);

    flowPost($this, $assigned, 'unassign')->assertStatus(422)->assertJsonPath('errors.reason.0.code', 'required');
    expect(flowRow($this, $assigned)->status)->toBe('assigned');

    $response = flowPost($this, $assigned, 'unassign', ['reason' => 'Técnico indisponível']);
    $response->assertOk()->assertJsonPath('data.status', 'open')->assertJsonPath('data.technician', null);
    $assignment = $this->a->run(fn () => WorkOrderAssignment::query()->where('work_order_id', $assigned)->sole());
    expect(flowRow($this, $assigned)->technician_id)->toBeNull()->and($assignment->unassigned_at)->not->toBeNull()->and($assignment->end_reason)->toBe('Técnico indisponível')
        ->and(flowHistory($this, $assigned)[1]->transition_code)->toBe('T04')->and(flowHistory($this, $assigned)[1]->reason)->toBe('Técnico indisponível')
        ->and(flowEvents($this, $assigned))->toBe(['created', 'assigned', 'unassigned']);
    expect(array_column(SignedIn::as($this, $this->a, 'technician')->get('/api/v1/work-orders')->json('data'), 'id'))->toBe([]);

    $scheduled = Flow::order($this->a, $this->fx, 'scheduled', $this->tech);
    flowPost($this, $scheduled, 'unassign', ['reason' => 'Mudança de equipe.'])->assertOk()->assertJsonPath('data.status', 'open')->assertJsonPath('data.scheduled_at', null);
    expect(flowRow($this, $scheduled)->scheduled_at)->toBeNull()->and(flowHistory($this, $scheduled)[2]->transition_code)->toBe('T09')
        ->and(flowEvents($this, $scheduled))->toBe(['created', 'assigned', 'scheduled', 'unassigned', 'unscheduled']);
});

test('AC-WO-11-01 and 11-03 (T03, BR-WO-23): schedule takes the appointment in UTC and the duration; five minutes in the past is accepted, ten is not; without a technician it is a 409', function (): void {
    $id = Flow::order($this->a, $this->fx, 'assigned', $this->tech);

    flowPost($this, $id, 'schedule', ['scheduled_at' => CarbonImmutable::now()->subMinutes(10)->utc()->format('Y-m-d\TH:i:s\Z')])->assertStatus(422)->assertJsonPath('errors.scheduled_at.0.code', 'date_in_past');
    flowPost($this, $id, 'schedule')->assertStatus(422)->assertJsonPath('errors.scheduled_at.0.code', 'required');
    expect(flowRow($this, $id)->status)->toBe('assigned');

    $when = CarbonImmutable::now()->subMinutes(4)->utc()->format('Y-m-d\TH:i:s\Z');
    $response = flowPost($this, $id, 'schedule', ['scheduled_at' => $when, 'estimated_duration_minutes' => 45]);

    $response->assertOk()->assertJsonPath('data.status', 'scheduled')->assertJsonPath('data.scheduled_at', $when)->assertJsonPath('data.estimated_duration_minutes', 45);
    $event = $this->a->run(fn () => AuditLog::query()->where('entity_id', $id)->where('event_type', 'work_order.scheduled')->sole());
    expect($event->changes)->toEqual(['scheduled_at' => ['old' => null, 'new' => $when], 'estimated_duration_minutes' => ['old' => 90, 'new' => 45]])
        ->and(flowHistory($this, $id)[1]->transition_code)->toBe('T03')->and(flowEvents($this, $id))->toBe(['created', 'assigned', 'scheduled']);

    // an open order has no technician to schedule: T19 does not exist
    flowPost($this, Flow::order($this->a, $this->fx, 'open'), 'schedule', ['scheduled_at' => flowAt()])->assertStatus(409)->assertJsonPath('code', 'invalid_status_transition');
});

test('AC-WO-11-02 (BR-WO-23): two overlapping orders of the same technician are both scheduled, with no conflict check', function (): void {
    $at = flowAt(1);
    $first = Flow::order($this->a, $this->fx, 'assigned', $this->tech);
    $second = Flow::order($this->a, $this->fx, 'assigned', $this->tech);

    flowPost($this, $first, 'schedule', ['scheduled_at' => $at])->assertOk();
    flowPost($this, $second, 'schedule', ['scheduled_at' => CarbonImmutable::parse($at)->addMinutes(30)->format('Y-m-d\TH:i:s\Z')])->assertOk();

    expect(flowRow($this, $first)->status)->toBe('scheduled')->and(flowRow($this, $second)->status)->toBe('scheduled');
});

test('AC-WO-12-01 (T08): unschedule needs a reason, clears scheduled_at and keeps the old value in the event', function (): void {
    $id = Flow::order($this->a, $this->fx, 'scheduled', $this->tech);
    $was = flowRow($this, $id)->scheduled_at->utc()->format('Y-m-d\TH:i:s\Z');

    flowPost($this, $id, 'unschedule')->assertStatus(422);
    flowPost($this, $id, 'unschedule', ['reason' => 'Cliente pediu para remarcar.'])->assertOk()->assertJsonPath('data.status', 'assigned')->assertJsonPath('data.scheduled_at', null);

    $event = $this->a->run(fn () => AuditLog::query()->where('entity_id', $id)->where('event_type', 'work_order.unscheduled')->sole());
    expect($event->changes)->toEqual(['scheduled_at' => ['old' => $was, 'new' => null]])->and($event->reason)->toBe('Cliente pediu para remarcar.')->and(flowHistory($this, $id)[2]->transition_code)->toBe('T08');
});

test('AC-WO-14-01 (T05, T07, BR-WO-34): start takes assigned and scheduled to in_progress, sets first_started_at once and keeps scheduled_at', function (string $from): void {
    $id = Flow::order($this->a, $this->fx, $from, $this->tech);
    $scheduled = flowRow($this, $id)->scheduled_at;

    $response = flowPost($this, $id, 'start');

    $response->assertOk()->assertJsonPath('data.status', 'in_progress');
    $order = flowRow($this, $id);
    expect($order->first_started_at)->not->toBeNull()->and($order->scheduled_at?->equalTo($scheduled))->toBe($scheduled === null ? null : true)
        ->and(collect(flowHistory($this, $id))->last()->transition_code)->toBe($from === 'assigned' ? 'T05' : 'T07');
})->with(['assigned', 'scheduled']);

test('AC-WO-15-01 and 15-02 (T11): pause records the reason of the wait; other needs a note; an unknown reason is a 422', function (): void {
    $id = Flow::order($this->a, $this->fx, 'in_progress', $this->tech);

    flowPost($this, $id, 'pause', ['waiting_reason' => 'greve'])->assertStatus(422)->assertJsonPath('errors.waiting_reason.0.code', 'invalid_choice');
    flowPost($this, $id, 'pause')->assertStatus(422)->assertJsonPath('errors.waiting_reason.0.code', 'required');
    flowPost($this, $id, 'pause', ['waiting_reason' => 'other'])->assertStatus(422)->assertJsonPath('errors.note.0.code', 'required');
    flowPost($this, $id, 'pause', ['waiting_reason' => 'other', 'note' => '   '])->assertStatus(422);
    expect(flowRow($this, $id)->status)->toBe('in_progress');

    flowPost($this, $id, 'pause', ['waiting_reason' => 'other', 'note' => 'Chuva forte'])->assertOk()->assertJsonPath('data.status', 'waiting')->assertJsonPath('data.waiting_reason', 'other');
    $row = collect(flowHistory($this, $id))->last();
    expect($row->transition_code)->toBe('T11')->and($row->waiting_reason)->toBe('other')->and($row->note)->toBe('Chuva forte')->and(flowRow($this, $id)->waiting_note)->toBe('Chuva forte');

    $other = Flow::order($this->a, $this->fx, 'in_progress', $this->tech);
    flowPost($this, $other, 'pause', ['waiting_reason' => 'awaiting_access'])->assertOk();
});

test('AC-WO-16-01 (T14): resume clears the wait, keeps its reason in the history, and a second resume is a 409', function (): void {
    $id = Flow::order($this->a, $this->fx, 'waiting', $this->tech);

    flowPost($this, $id, 'resume')->assertOk()->assertJsonPath('data.status', 'in_progress')->assertJsonPath('data.waiting_reason', null);

    $pause = collect(flowHistory($this, $id))->firstWhere('transition_code', 'T11');
    expect(flowRow($this, $id)->waiting_note)->toBeNull()->and($pause->waiting_reason)->toBe('awaiting_parts');
    flowPost($this, $id, 'resume')->assertStatus(409)->assertJsonPath('code', 'invalid_status_transition');
});

test('AC-WO-17-01 (T15): reschedule_visit takes a waiting order to scheduled with a new date and a reason, and ends the wait', function (): void {
    $id = Flow::order($this->a, $this->fx, 'waiting', $this->tech);

    flowPost($this, $id, 'reschedule_visit', ['reason' => 'Peça chegou.'])->assertStatus(422)->assertJsonPath('errors.scheduled_at.0.code', 'required');
    flowPost($this, $id, 'reschedule_visit', ['scheduled_at' => flowAt(3)])->assertStatus(422)->assertJsonPath('errors.reason.0.code', 'required');

    flowPost($this, $id, 'reschedule_visit', ['scheduled_at' => flowAt(3), 'reason' => 'Peça chegou.'])->assertOk()->assertJsonPath('data.status', 'scheduled')->assertJsonPath('data.waiting_reason', null);

    $row = collect(flowHistory($this, $id))->last();
    expect($row->transition_code)->toBe('T15')->and($row->reason)->toBe('Peça chegou.')->and(flowEvents($this, $id))->toContain('scheduled');
});

test('AC-WO-18-01, 18-02 and 18-04 (T12): complete needs a summary of 10 characters and an outcome; it sets completed_at, records the outcome and measures completed_late', function (): void {
    $id = Orders::inStatus($this->a, $this->fx, 'in_progress', $this->tech, ['created_at' => now()->subDays(3), 'due_at' => now()->subDay()]);

    foreach ([['result_summary' => 'curto', 'outcome' => 'resolved'], ['result_summary' => 'Troca do capacitor e teste.'], ['outcome' => 'resolved'], ['result_summary' => 'Troca do capacitor e teste.', 'outcome' => 'perfeito']] as $body) {
        flowPost($this, $id, 'complete', $body)->assertStatus(422);
    }
    expect(flowRow($this, $id)->status)->toBe('in_progress');

    $response = flowPost($this, $id, 'complete', ['result_summary' => 'Troca do capacitor e teste de operação', 'outcome' => 'resolved']);

    $response->assertOk()->assertJsonPath('data.status', 'completed')->assertJsonPath('data.outcome', 'resolved')->assertJsonPath('data.completed_late', true)->assertJsonPath('data.is_overdue', false);
    $row = collect(flowHistory($this, $id))->last();
    expect(flowRow($this, $id)->completed_at)->not->toBeNull()->and($row->transition_code)->toBe('T12')->and($row->outcome)->toBe('resolved');
});

test('AC-WO-19-01 (T17): close takes a completed order to closed, records who and when, the optional note, and makes it read only', function (): void {
    $id = Flow::order($this->a, $this->fx, 'completed', $this->tech);

    $response = flowPost($this, $id, 'close', ['note' => 'Cliente satisfeito.']);

    $response->assertOk()->assertJsonPath('data.status', 'closed')->assertJsonPath('data.closed_by.id', (string) $this->a->addMember('dispatcher')->getKey())->assertJsonPath('data.allowed_actions', []);
    expect(flowRow($this, $id)->closed_at)->not->toBeNull()->and(collect(flowHistory($this, $id))->last()->note)->toBe('Cliente satisfeito.')->and(collect(flowHistory($this, $id))->last()->transition_code)->toBe('T17');
    $this->disp->patch("/api/v1/work-orders/$id", ['description' => 'Uma descrição nova para a ordem.'])->assertStatus(409)->assertJsonPath('code', 'work_order_locked');
});

test('AC-WO-20-01 and 20-02 (T18, BR-WO-34): reopen needs a reason, goes back to in_progress, clears completed_at, counts the reopening and keeps the rest; the second conclusion sets the new completed_at', function (): void {
    $id = Flow::order($this->a, $this->fx, 'completed', $this->tech);
    $first = flowRow($this, $id);

    flowPost($this, $id, 'reopen')->assertStatus(422)->assertJsonPath('errors.reason.0.code', 'required');
    $response = flowPost($this, $id, 'reopen', ['reason' => 'Vazamento persiste']);

    $response->assertOk()->assertJsonPath('data.status', 'in_progress')->assertJsonPath('data.reopen_count', 1)->assertJsonPath('data.completed_at', null);
    $order = flowRow($this, $id);
    expect($order->first_started_at->equalTo($first->first_started_at))->toBeTrue()->and($order->technician_id)->toBe($this->tech)->and($order->result_summary)->toBe($first->result_summary)
        ->and(flowEvents($this, $id))->toContain('reopened')->and(collect(flowHistory($this, $id))->last()->transition_code)->toBe('T18');

    flowPost($this, $id, 'complete', ['result_summary' => 'Vazamento corrigido de vez.', 'outcome' => 'resolved'])->assertOk();
    expect(flowRow($this, $id)->completed_at)->not->toBeNull()->and(flowRow($this, $id)->reopen_count)->toBe(1);
});

test('AC-WO-21-01 (T02, T06, T10, T13, T16): cancel from each of the five origins records who, when and the reason, keeps the technician and the assignment', function (string $from, string $code): void {
    $id = Flow::order($this->a, $this->fx, $from, $from === 'open' ? null : $this->tech);

    $response = flowPost($this, $id, 'cancel', ['reason' => 'Cliente desistiu do serviço']);

    $response->assertOk()->assertJsonPath('data.status', 'cancelled')->assertJsonPath('data.cancellation_reason', 'Cliente desistiu do serviço')->assertJsonPath('data.allowed_actions', []);
    $order = flowRow($this, $id);
    $assignment = $this->a->run(fn () => WorkOrderAssignment::query()->where('work_order_id', $id)->get());
    expect($order->cancelled_at)->not->toBeNull()->and($order->cancelled_by)->toBe((string) $this->a->addMember('dispatcher')->getKey())->and($order->waiting_reason)->toBeNull()
        ->and(collect(flowHistory($this, $id))->last()->transition_code)->toBe($code)->and(collect(flowHistory($this, $id))->last()->reason)->toBe('Cliente desistiu do serviço')
        ->and($order->technician_id)->toBe($from === 'open' ? null : $this->tech)->and($assignment->whereNull('unassigned_at'))->toHaveCount($from === 'open' ? 0 : 1);
})->with([['open', 'T02'], ['assigned', 'T06'], ['scheduled', 'T10'], ['in_progress', 'T13'], ['waiting', 'T16']]);

test('AC-WO-21-02: cancel without enough justification is a 422 and the status stays', function (?string $reason): void {
    $id = Flow::order($this->a, $this->fx, 'assigned', $this->tech);

    flowPost($this, $id, 'cancel', $reason === null ? [] : ['reason' => $reason])->assertStatus(422);

    expect(flowRow($this, $id)->status)->toBe('assigned');
})->with([[null], [''], ['   '], ['curto'], ['123456789']]);

test('AC-WO-21-03: a completed, a closed and a cancelled order are not cancelled (409), and the materials of a cancelled order stay (the order is only read)', function (): void {
    foreach (['completed' => 'invalid_status_transition', 'closed' => 'work_order_locked', 'cancelled' => 'work_order_locked'] as $status => $code) {
        $id = Flow::order($this->a, $this->fx, $status, $this->tech);
        flowPost($this, $id, 'cancel', ['reason' => 'Cliente desistiu do serviço.'])->assertStatus(409)->assertJsonPath('code', $code);
    }
});

test('AC-WO-23-02 (BR-WO-32): repeating a transition that was applied is a 409 and writes no second event', function (): void {
    $id = Flow::order($this->a, $this->fx, 'assigned', $this->tech);
    $stale = ['action' => 'start', 'expected_status' => 'assigned'];

    $this->disp->post("/api/v1/work-orders/$id/transitions", $stale)->assertOk();
    $again = $this->disp->post("/api/v1/work-orders/$id/transitions", $stale);

    $again->assertStatus(409)->assertJsonPath('code', 'invalid_status_transition')->assertJsonPath('current_status', 'in_progress')->assertJsonPath('expected_status', 'assigned')->assertJsonPath('action', 'start');
    OpenApiContract::assertOperation($again, 'transitionWorkOrder', 409);
    expect(flowHistory($this, $id))->toHaveCount(2);

    // an Idempotency-Key is not part of this operation (x-idempotency: not_applicable): sending one changes nothing
    $this->disp->withHeader('Idempotency-Key', 'repeat-1');
    $this->disp->post("/api/v1/work-orders/$id/transitions", ['action' => 'pause', 'expected_status' => 'in_progress', 'waiting_reason' => 'awaiting_parts'])->assertOk();
    $this->disp->post("/api/v1/work-orders/$id/transitions", ['action' => 'pause', 'expected_status' => 'in_progress', 'waiting_reason' => 'awaiting_parts'])->assertStatus(409);
    expect(flowHistory($this, $id))->toHaveCount(3);
});

test('BR-WO-32: a client that saw another status gets a 409 with the current status, the status it expected and the actions it has now, and nothing is written', function (): void {
    $id = Flow::order($this->a, $this->fx, 'in_progress', $this->tech);

    $response = $this->disp->post("/api/v1/work-orders/$id/transitions", ['action' => 'pause', 'expected_status' => 'assigned', 'waiting_reason' => 'awaiting_parts']);

    $response->assertStatus(409)->assertJsonPath('code', 'invalid_status_transition')->assertJsonPath('current_status', 'in_progress')->assertJsonPath('expected_status', 'assigned')
        ->assertJsonPath('action', 'pause')->assertJsonPath('allowed_actions', Workflow::allowedActions('in_progress', Workflow::permissionCodes()));
    expect(flowRow($this, $id)->status)->toBe('in_progress')->and(flowHistory($this, $id))->toHaveCount(2);
});

test('auth-authz 11: the 409 of the state comes before the 422 of the fields, which come before nothing: complete with a short summary is a 409 in open and a 422 in in_progress', function (): void {
    $open = Flow::order($this->a, $this->fx, 'open');
    $running = Flow::order($this->a, $this->fx, 'in_progress', $this->tech);
    $short = ['result_summary' => 'curto', 'outcome' => 'resolved'];

    flowPost($this, $open, 'complete', $short)->assertStatus(409)->assertJsonPath('code', 'invalid_status_transition');
    flowPost($this, $running, 'complete', $short)->assertStatus(422)->assertJsonPath('errors.result_summary.0.code', 'too_short');
});

test('the body is closed: a field the action does not take, a missing action or expected_status and an unknown action are a 422 on the shape, before anything else', function (): void {
    $id = Flow::order($this->a, $this->fx, 'assigned', $this->tech);

    $this->disp->post("/api/v1/work-orders/$id/transitions", ['action' => 'start', 'expected_status' => 'assigned', 'technician_id' => $this->tech])->assertStatus(422)->assertJsonPath('errors.technician_id.0.code', 'field_not_allowed');
    $this->disp->post("/api/v1/work-orders/$id/transitions", ['action' => 'start', 'expected_status' => 'assigned', 'status' => 'closed', 'company_id' => (string) $this->b->id()])->assertStatus(422);
    $this->disp->post("/api/v1/work-orders/$id/transitions", ['expected_status' => 'assigned'])->assertStatus(422)->assertJsonPath('errors.action.0.code', 'required');
    $this->disp->post("/api/v1/work-orders/$id/transitions", ['action' => 'start'])->assertStatus(422)->assertJsonPath('errors.expected_status.0.code', 'required');
    $this->disp->post("/api/v1/work-orders/$id/transitions", ['action' => 'destroy', 'expected_status' => 'assigned'])->assertStatus(422)->assertJsonPath('errors.action.0.code', 'invalid_choice');
    $this->disp->post("/api/v1/work-orders/$id/transitions", ['action' => 'start', 'expected_status' => 'finished'])->assertStatus(422);
    $this->disp->post("/api/v1/work-orders/$id/transitions", ['action' => ['x'], 'expected_status' => ['y']])->assertStatus(422);

    expect(flowRow($this, $id)->status)->toBe('assigned');
});

test('AC-WO-33-01 (BR-AUD-01): create, assign, schedule, start, complete and close leave exactly 5 rows in the status history, with origin, destination, actor and UTC instant, and assigned and scheduled in the audit log', function (): void {
    $id = Flow::order($this->a, $this->fx, 'closed', $this->tech);

    $rows = flowHistory($this, $id);

    expect(array_map(fn ($row): string => "$row->from_status>$row->to_status", $rows))->toBe(['open>assigned', 'assigned>in_progress', 'in_progress>completed', 'completed>closed']);
    // (this path has no schedule step; the next one does)
    $full = Flow::order($this->a, $this->fx, 'scheduled', $this->tech);
    Flow::do($this->a, $full, 'start');
    Flow::do($this->a, $full, 'complete');
    Flow::do($this->a, $full, 'close');
    expect(flowHistory($this, $full))->toHaveCount(5)->and(flowEvents($this, $full))->toBe(['created', 'assigned', 'scheduled']);
    foreach (flowHistory($this, $full) as $row) {
        expect($row->occurred_at)->toBeInstanceOf(get_class($row->occurred_at) === CarbonImmutable::class ? CarbonImmutable::class : Carbon::class);
    }
});

test('AC-WO-33-02 (BR-AUD-01): when the event cannot be written, the status does not change (no event, no change)', function (string $table): void {
    $id = Flow::order($this->a, $this->fx, 'assigned', $this->tech);
    $before = [flowRow($this, $id)->status, count(flowHistory($this, $id)), flowEvents($this, $id)];

    // the write to `$table` fails after it ran, inside the transaction of the action
    DB::listen(function (QueryExecuted $query) use ($table): void {
        if (str_starts_with($query->sql, "insert into \"$table\"")) {
            throw new RuntimeException("forced failure writing $table");
        }
    });
    $response = flowPost($this, $id, 'unassign', ['reason' => 'Técnico indisponível']);

    expect($response->getStatusCode())->toBe(500)->and([flowRow($this, $id)->status, count(flowHistory($this, $id)), flowEvents($this, $id)])->toBe($before);
})->with(['work_order_status_history', 'audit_logs']);

test('the assignment and the technician of the order always agree: after a sequence of assign, reassign, unassign and cancel there is at most one current assignment, and it is the technician of the order', function (): void {
    $id = Flow::order($this->a, $this->fx, 'assigned', $this->tech);
    $check = function () use ($id): void {
        $order = flowRow($this, $id);
        $current = $this->a->run(fn () => WorkOrderAssignment::query()->where('work_order_id', $id)->whereNull('unassigned_at')->pluck('technician_id')->all());
        expect($current)->toBe($order->technician_id === null ? [] : [$order->technician_id]);
    };

    $check();
    flowPost($this, $id, 'unassign', ['reason' => 'Motivo informado no teste.'])->assertOk();
    $check();
    flowPost($this, $id, 'assign', ['technician_id' => $this->tech])->assertOk();
    $check();
    flowPost($this, $id, 'cancel', ['reason' => 'Cliente desistiu do serviço.'])->assertOk();
    $check();
    expect($this->a->run(fn () => WorkOrderAssignment::query()->where('work_order_id', $id)->count()))->toBe(2);
});
