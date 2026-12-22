<?php

use App\Modules\Identity\Models\CompanyUser;
use App\Modules\Identity\Models\User;
use App\Modules\Workforce\Models\Technician;
use App\Modules\WorkOrders\Actions\ReassignWorkOrder;
use App\Modules\WorkOrders\Actions\TransitionWorkOrder;
use App\Modules\WorkOrders\Models\WorkOrder;
use App\Modules\WorkOrders\Models\WorkOrderAssignment;
use App\Modules\WorkOrders\Models\WorkOrderStatusHistory;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\Support\Cleanup;
use Tests\Support\Flow;
use Tests\Support\Orders;
use Tests\Support\ParallelWorkers;
use Tests\Support\ResetValkey;
use Tests\Support\Tenants;

// US-WO-23 (AC-WO-23-01), BR-WO-32, the global lock order, AC-TEC-03-02, AC-SEC-06-01: the races of the workflow, with REAL PHP processes
// (each with its own connection). A process holds the lock it takes for two seconds (a hook on its own queries in tests/Support/order-worker.php, not in the
// production code) and the other starts half a second later and meets it; without the lock in the production code the second does not wait and acts on the
// state from before the commit, which each test below notices. Whatever the order, exactly one of two incompatible actions wins and the other is an answer of
// the contract (409 or 422), never a 500 and never a deadlock.

beforeEach(function (): void {
    ResetValkey::all();
    Cleanup::all();
    $this->a = Tenants::create('Empresa A');
    $this->fx = Orders::fixtures($this->a);
    $this->tech = Orders::technician($this->a);
    $this->techUser = (string) $this->a->addMember('technician')->getKey();
});

afterEach(function (): void {
    ResetValkey::all();
    Cleanup::all();
});

function raceFlow(object $test, string $type, array $extra = []): array
{
    return [['company' => $test->a->id(), 'user' => (string) $test->a->owner->getKey(), 'type' => $type, ...$extra]];
}

/** @return array<string, array<string, mixed>> the answers by label */
function runFlow(array ...$tasks): array
{
    return collect(ParallelWorkers::run($tasks, bootSeconds: 5.0, script: __DIR__.'/../../Support/order-worker.php'))->keyBy('label')->all();
}

function orderState(object $test, string $id): array
{
    return $test->a->run(fn () => [
        ...WorkOrder::query()->whereKey($id)->first()->only(['status', 'technician_id']),
        'rows' => WorkOrderStatusHistory::query()->where('work_order_id', $id)->count(),
        'current' => WorkOrderAssignment::query()->where('work_order_id', $id)->whereNull('unassigned_at')->count(),
    ]);
}

/** The action as a task: `transition`, with the status the client saw. */
/** Another technician of the company (a new user with the role and the profile): the id of the profile. */
function raceTechnician(object $test): string
{
    $user = User::factory()->create();
    $test->a->run(fn () => CompanyUser::query()->create(['user_id' => $user->getKey(), 'role_key' => 'technician']));

    return Orders::technician($test->a, $user);
}

function raceStep(string $order, string $action, string $status, array $fields = []): array
{
    return ['order' => $order, 'action' => $action, 'body' => ['expected_status' => $status, ...$fields]];
}

test('AC-TEC-03-02: an assignment that holds the lock of the link makes the deactivation of the user wait, and the deactivation then SEES the order and is a 409 technician_has_active_orders', function (): void {
    $id = Flow::order($this->a, $this->fx, 'open');

    $lines = runFlow(
        raceFlow($this, 'transition', ['label' => 'assign', ...raceStep($id, 'assign', 'open', ['technician_id' => $this->tech]), 'hold' => ['table' => '"company_user"', 'lock' => 'for update', 'hold_ms' => 2000]]),
        raceFlow($this, 'deactivate_user', ['label' => 'deactivate', 'user_to_change' => $this->techUser, 'delay_ms' => 500]),
    );

    expect($lines['assign']['ok'])->toBeTrue()->and($lines['deactivate']['ok'])->toBeFalse()->and($lines['deactivate']['error'])->toBe('technician_has_active_orders')
        ->and($lines['deactivate']['finished_at'] - $lines['deactivate']['started_at'])->toBeGreaterThan(1.0)
        ->and(orderState($this, $id))->toBe(['status' => 'assigned', 'technician_id' => $this->tech, 'rows' => 1, 'current' => 1]);
    $this->a->run(fn () => expect(CompanyUser::query()->where('user_id', $this->techUser)->value('status'))->toBe('active')->and(Technician::query()->whereKey($this->tech)->value('is_active'))->toBeTrue());
});

test('AC-TEC-03-02: the other way round, a deactivation that holds the lock of the link commits first, and the assignment waits and is a 422 on technician_id: no order is given to an inactive technician', function (): void {
    $id = Flow::order($this->a, $this->fx, 'open');

    $lines = runFlow(
        raceFlow($this, 'deactivate_user', ['label' => 'deactivate', 'user_to_change' => $this->techUser, 'hold' => ['table' => '"company_user"', 'lock' => 'for update', 'hold_ms' => 2000]]),
        raceFlow($this, 'transition', ['label' => 'assign', ...raceStep($id, 'assign', 'open', ['technician_id' => $this->tech]), 'delay_ms' => 500]),
    );

    expect($lines['deactivate']['ok'])->toBeTrue()->and($lines['assign']['ok'])->toBeFalse()->and($lines['assign']['error'])->toBe('validation_failed')->and($lines['assign']['fields']['technician_id'])->toBe('reference_inactive')
        ->and($lines['assign']['finished_at'] - $lines['assign']['started_at'])->toBeGreaterThan(1.0)
        ->and(orderState($this, $id))->toBe(['status' => 'open', 'technician_id' => null, 'rows' => 0, 'current' => 0]);
});

test('assign x deactivate the TECHNICIAN (the profile route): the profile lock is held by the assignment, the deactivation waits, sees the order and is a 409; and the other way round the assignment is a 422', function (): void {
    $id = Flow::order($this->a, $this->fx, 'open');

    $lines = runFlow(
        raceFlow($this, 'transition', ['label' => 'assign', ...raceStep($id, 'assign', 'open', ['technician_id' => $this->tech]), 'hold' => ['table' => '"technicians"', 'lock' => 'for update', 'hold_ms' => 2000]]),
        raceFlow($this, 'deactivate_technician', ['label' => 'deactivate', 'technician' => $this->tech, 'delay_ms' => 500]),
    );
    expect($lines['assign']['ok'])->toBeTrue()->and($lines['deactivate']['error'])->toBe('technician_has_active_orders')->and($lines['deactivate']['finished_at'] - $lines['deactivate']['started_at'])->toBeGreaterThan(1.0);

    $other = Flow::order($this->a, $this->fx, 'open');
    $second = raceTechnician($this);
    $secondUser = $this->a->run(fn () => (string) Technician::query()->whereKey($second)->value('user_id'));
    $lines = runFlow(
        raceFlow($this, 'deactivate_technician', ['label' => 'deactivate', 'technician' => $second, 'hold' => ['table' => '"technicians"', 'lock' => 'for update', 'hold_ms' => 2000]]),
        raceFlow($this, 'transition', ['label' => 'assign', ...raceStep($other, 'assign', 'open', ['technician_id' => $second]), 'delay_ms' => 500]),
    );
    expect($lines['deactivate']['ok'])->toBeTrue()->and($lines['assign']['ok'])->toBeFalse()->and($lines['assign']['fields']['technician_id'])->toBe('reference_inactive')
        ->and(orderState($this, $other)['status'])->toBe('open')->and($secondUser)->not->toBe('');
});

test('assign x a change of the role of the technician: the order is seen by the change (409) or the assignment is refused (422), never an order of a dispatcher', function (): void {
    $id = Flow::order($this->a, $this->fx, 'open');

    $lines = runFlow(
        raceFlow($this, 'transition', ['label' => 'assign', ...raceStep($id, 'assign', 'open', ['technician_id' => $this->tech]), 'hold' => ['table' => '"company_user"', 'lock' => 'for update', 'hold_ms' => 2000]]),
        raceFlow($this, 'change_role', ['label' => 'role', 'user_to_change' => $this->techUser, 'role' => 'dispatcher', 'delay_ms' => 500]),
    );
    expect($lines['assign']['ok'])->toBeTrue()->and($lines['role']['error'])->toBe('technician_has_active_orders');
    $this->a->run(fn () => expect(CompanyUser::query()->where('user_id', $this->techUser)->value('role_key'))->toBe('technician'));

    $other = Flow::order($this->a, $this->fx, 'open');
    $second = raceTechnician($this);
    $secondUser = $this->a->run(fn () => (string) Technician::query()->whereKey($second)->value('user_id'));
    $lines = runFlow(
        raceFlow($this, 'change_role', ['label' => 'role', 'user_to_change' => $secondUser, 'role' => 'dispatcher', 'hold' => ['table' => '"company_user"', 'lock' => 'for update', 'hold_ms' => 2000]]),
        raceFlow($this, 'transition', ['label' => 'assign', ...raceStep($other, 'assign', 'open', ['technician_id' => $second]), 'delay_ms' => 500]),
    );
    expect($lines['role']['ok'])->toBeTrue()->and($lines['assign']['ok'])->toBeFalse()->and($lines['assign']['fields']['technician_id'])->toBe('reference_inactive')
        ->and(orderState($this, $other)['technician_id'])->toBeNull();
});

test('reassign x deactivate the NEW technician is the same lock: the reassignment keeps the old one or the deactivation sees the order', function (): void {
    $id = Flow::order($this->a, $this->fx, 'assigned', $this->tech);
    $second = raceTechnician($this);
    $secondUser = $this->a->run(fn () => (string) Technician::query()->whereKey($second)->value('user_id'));

    $lines = runFlow(
        raceFlow($this, 'reassign', ['label' => 'reassign', 'order' => $id, 'body' => ['expected_status' => 'assigned', 'technician_id' => $second, 'reason' => 'Troca combinada.'], 'hold' => ['table' => '"company_user"', 'lock' => 'for update', 'hold_ms' => 2000]]),
        raceFlow($this, 'deactivate_user', ['label' => 'deactivate', 'user_to_change' => $secondUser, 'delay_ms' => 500]),
    );

    expect($lines['reassign']['ok'])->toBeTrue()->and($lines['deactivate']['error'])->toBe('technician_has_active_orders')
        ->and(orderState($this, $id)['technician_id'])->toBe($second)->and(orderState($this, $id)['current'])->toBe(1);
});

test('AC-WO-23-01 (BR-WO-32): start and cancel at the same moment, whoever takes the lock first: exactly one is a 200, the other is a 409 with the answer of the contract, and there is ONE new row in the history', function (string $first): void {
    $id = Flow::order($this->a, $this->fx, 'scheduled', $this->tech);
    $before = orderState($this, $id)['rows'];
    $task = fn (string $label, string $action, array $extra) => raceFlow($this, 'transition', ['label' => $label, ...raceStep($id, $action, 'scheduled', $extra)]);
    $hold = ['hold' => ['table' => '"work_orders"', 'lock' => 'for update', 'hold_ms' => 2000]];
    $start = $task('start', 'start', []);
    $cancel = $task('cancel', 'cancel', ['reason' => 'Cliente desistiu do serviço.']);
    $start[0] += $first === 'start' ? $hold : ['delay_ms' => 500];
    $cancel[0] += $first === 'cancel' ? $hold : ['delay_ms' => 500];

    $lines = runFlow($start, $cancel);

    $winner = $first;
    $loser = $first === 'start' ? 'cancel' : 'start';
    expect($lines[$winner]['ok'])->toBeTrue()->and($lines[$loser]['ok'])->toBeFalse()
        // the loser is refused by what it finds on the locked row: the status moved (409 invalid_status_transition) or the order is read only (work_order_locked)
        ->and($lines[$loser]['error'])->toBe($first === 'cancel' ? 'work_order_locked' : 'invalid_status_transition')
        ->and($lines[$loser]['finished_at'] - $lines[$loser]['started_at'])->toBeGreaterThan(1.0);
    $state = orderState($this, $id);
    expect($state['rows'])->toBe($before + 1)->and($state['status'])->toBe($first === 'start' ? 'in_progress' : 'cancelled');
})->with(['start', 'cancel']);

test('AC-WO-23-01: twelve processes ask for twelve different changes of the same in_progress order at once: exactly one wins, the other eleven are 409, and the history has one new row', function (): void {
    $id = Flow::order($this->a, $this->fx, 'in_progress', $this->tech);
    $before = orderState($this, $id)['rows'];
    $tasks = [];
    foreach (range(1, 12) as $i) {
        $action = ['pause', 'complete', 'cancel'][$i % 3];
        $fields = match ($action) {
            'pause' => ['waiting_reason' => 'awaiting_parts'],
            'complete' => ['result_summary' => 'Serviço executado e testado.', 'outcome' => 'resolved'],
            'cancel' => ['reason' => 'Cliente desistiu do serviço.'],
        };
        $tasks[] = raceFlow($this, 'transition', ['label' => "p$i", ...raceStep($id, $action, 'in_progress', $fields)]);
    }

    $lines = collect(ParallelWorkers::run($tasks, bootSeconds: 5.0, script: __DIR__.'/../../Support/order-worker.php'));

    $won = $lines->where('ok', true);
    $lost = $lines->where('ok', false);
    expect($won)->toHaveCount(1)->and($lost)->toHaveCount(11)
        ->and($lost->pluck('error')->unique()->values()->all())->toBeIn([['invalid_status_transition'], ['invalid_status_transition', 'work_order_locked'], ['work_order_locked', 'invalid_status_transition'], ['work_order_locked']])
        ->and(orderState($this, $id)['rows'])->toBe($before + 1);
});

test('two dispatchers assign the same open order to two technicians at once: one wins, the other is a 409, and there is one current assignment, the one of the order', function (): void {
    $id = Flow::order($this->a, $this->fx, 'open');
    $second = raceTechnician($this);

    $lines = runFlow(
        raceFlow($this, 'transition', ['label' => 'one', ...raceStep($id, 'assign', 'open', ['technician_id' => $this->tech])]),
        raceFlow($this, 'transition', ['label' => 'two', ...raceStep($id, 'assign', 'open', ['technician_id' => $second])]),
    );

    expect(array_column($lines, 'ok'))->toContain(true)->and(array_filter(array_column($lines, 'ok')))->toHaveCount(1);
    $state = orderState($this, $id);
    $winner = $lines['one']['ok'] ? $this->tech : $second;
    expect($state['technician_id'])->toBe($winner)->and($state['current'])->toBe(1)->and($state['rows'])->toBe(1);
    expect(collect($lines)->first(fn (array $line): bool => ! $line['ok'])['error'])->toBe('invalid_status_transition');
});

test('two reassignments of the same order at once both succeed one after the other (the status does not change), and the assignments stay whole: one current, the order points at it', function (): void {
    $id = Flow::order($this->a, $this->fx, 'assigned', $this->tech);
    $second = raceTechnician($this);
    $third = raceTechnician($this);

    $lines = runFlow(
        raceFlow($this, 'reassign', ['label' => 'one', 'order' => $id, 'body' => ['expected_status' => 'assigned', 'technician_id' => $second, 'reason' => 'Primeira troca.']]),
        raceFlow($this, 'reassign', ['label' => 'two', 'order' => $id, 'body' => ['expected_status' => 'assigned', 'technician_id' => $third, 'reason' => 'Segunda troca.']]),
    );

    expect($lines['one']['ok'])->toBeTrue()->and($lines['two']['ok'])->toBeTrue();
    $this->a->run(function () use ($id): void {
        $current = WorkOrderAssignment::query()->where('work_order_id', $id)->whereNull('unassigned_at')->get();
        expect($current)->toHaveCount(1)->and($current[0]->technician_id)->toBe(WorkOrder::query()->whereKey($id)->value('technician_id'))
            ->and(WorkOrderAssignment::query()->where('work_order_id', $id)->count())->toBe(3);
    });
});

test('the global lock order: 8 pairs of an assignment and the deactivation of the same technician, at every offset, never deadlock and never leave an order with an inactive technician', function (): void {
    $results = [];
    foreach (range(1, 8) as $i) {
        $profile = raceTechnician($this);
        $user = User::query()->findOrFail($this->a->run(fn () => Technician::query()->whereKey($profile)->value('user_id')));
        $id = Flow::order($this->a, $this->fx, 'open');

        $lines = runFlow(
            raceFlow($this, 'transition', ['label' => 'assign', ...raceStep($id, 'assign', 'open', ['technician_id' => $profile]), 'delay_ms' => $i * 9]),
            raceFlow($this, 'deactivate_user', ['label' => 'deactivate', 'user_to_change' => (string) $user->getKey(), 'delay_ms' => 90 - $i * 9]),
        );

        // exactly one of the two wins, and the loser has the answer of the contract
        expect($lines['assign']['ok'] xor $lines['deactivate']['ok'])->toBeTrue("pair $i: ".json_encode($lines));
        expect($lines['assign']['ok'] ? $lines['deactivate']['error'] : $lines['assign']['error'])->toBeIn(['technician_has_active_orders', 'validation_failed']);
        $active = $this->a->run(fn () => (bool) Technician::query()->whereKey($profile)->value('is_active'));
        $assigned = orderState($this, $id)['technician_id'] === $profile;
        // the invariant of BR-TEC-03: an inactive technician has no active order
        expect($assigned && ! $active)->toBeFalse("pair $i: an order of an inactive technician");
        $results[] = $assigned ? 'assigned' : 'deactivated';
    }

    expect($results)->toHaveCount(8);
});

test('the global lock order: the locks of an assignment are taken in the global order, customer, order, link, profile, and a reassignment in the same order (the statements, in the order the database saw them)', function (): void {
    $id = Flow::order($this->a, $this->fx, 'open');
    $second = raceTechnician($this);
    $statements = [];
    DB::listen(function (QueryExecuted $query) use (&$statements): void {
        if (preg_match('/for (update|share)/i', $query->sql) === 1) {
            preg_match('/from "(\w+)"/', $query->sql, $table);
            $statements[] = ($table[1] ?? '?').' '.strtolower(preg_match('/for update/i', $query->sql) === 1 ? 'update' : 'share');
        }
    });

    $this->a->run(fn () => app(TransitionWorkOrder::class)->handle($this->a->owner, $id, 'assign', ['expected_status' => 'open', 'technician_id' => $this->tech]));
    $assign = $statements;
    $statements = [];
    $this->a->run(fn () => app(ReassignWorkOrder::class)->handle($this->a->owner, $id, ['expected_status' => 'assigned', 'technician_id' => $second, 'reason' => 'Troca combinada.']));
    $reassign = $statements;

    // customer (shared), order, link, profile: and the profile of the new technician is the last
    $expected = ['customers share', 'work_orders update', 'company_user update', 'technicians update'];
    expect(array_values(array_filter($assign, fn (string $s): bool => in_array($s, $expected, true))))->toBe($expected)
        ->and(array_values(array_filter($reassign, fn (string $s): bool => in_array($s, $expected, true))))->toBe($expected);
});
