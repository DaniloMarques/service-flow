<?php

use App\Modules\Identity\Models\CompanyUser;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Rbac\PermissionChecker;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Workforce\Models\Technician;
use App\Modules\WorkOrders\Actions\TransitionWorkOrder;
use App\Modules\WorkOrders\Models\WorkOrder;
use App\Modules\WorkOrders\Models\WorkOrderStatusHistory;
use App\Modules\WorkOrders\Support\Workflow;
use App\Modules\WorkOrders\Support\WorkOrderStatuses;
use App\Support\Http\ProblemException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Support\Flow;
use Tests\Support\OpenApiContract;
use Tests\Support\Orders;
use Tests\Support\ResetValkey;
use Tests\Support\SignedIn;
use Tests\Support\Tenants;

// US-SEC-06 (AC-SEC-06-01), US-SEC-08, AC-WO-08-02, AC-WO-14-02, AC-WO-19-02, AC-WO-20-02, AC-WO-21-03, BR-PER-04, BR-PER-09, auth-authz 11: the matrix
// role x action x status, in one parameterized test, against an oracle that is NOT the code: the permissions that business-rules.md 3.2 gives each
// role (Owner, Administrator and Dispatcher hold the six permissions of the workflow; the Technician only `work_orders.update_status`, and
// only in the orders that are his). The answer follows the order of the contract: 404 (not visible), 403 (no permission), 409 (state), 200.

uses(DatabaseTransactions::class);

/** The permissions of the workflow that each role holds, from business-rules.md 3.2 (the oracle of this test). */
const WORKFLOW_GRANTS = [
    'owner' => ['work_orders.assign', 'schedule.manage', 'work_orders.update_status', 'work_orders.close', 'work_orders.reopen', 'work_orders.cancel'],
    'administrator' => ['work_orders.assign', 'schedule.manage', 'work_orders.update_status', 'work_orders.close', 'work_orders.reopen', 'work_orders.cancel'],
    'dispatcher' => ['work_orders.assign', 'schedule.manage', 'work_orders.update_status', 'work_orders.close', 'work_orders.reopen', 'work_orders.cancel'],
    'technician' => ['work_orders.update_status'],
];

beforeEach(function (): void {
    ResetValkey::sessionsAndLimits();
    $this->a = Tenants::create('Empresa A');
    $this->b = Tenants::create('Empresa B');
    $this->fx = Orders::fixtures($this->a);
    $this->tech = Orders::technician($this->a);
    $other = User::factory()->create();
    $this->a->run(fn () => CompanyUser::query()->create(['user_id' => $other->getKey(), 'role_key' => 'technician']));
    $this->tech2 = Orders::technician($this->a, $other);
});

/** An order in the status, that belongs to the technician (or to the other one), taken there by the real workflow. */
function permsOrder(object $test, string $status, string $technician): string
{
    // `open` has no technician and a cancelled order may or may not: the technician is given while the order can still be assigned
    if ($status === 'cancelled') {
        return Flow::do($test->a, Flow::order($test->a, $test->fx, 'assigned', $technician), 'cancel')->getKey();
    }

    return Flow::order($test->a, $test->fx, $status, $status === 'open' ? null : $technician);
}

/** @return array{int, string|null} the status code the contract gives, and the code of the problem */
function permsExpected(string $role, bool $visible, string $action, string $status): array
{
    if (! $visible) {
        return [404, 'not_found'];
    }
    if (! in_array(Workflow::routePermission($action), WORKFLOW_GRANTS[$role], true)) {
        return [403, 'forbidden'];
    }
    if (Workflow::resolve($action, $status) === null) {
        return [409, WorkOrderStatuses::isLocked($status) ? 'work_order_locked' : 'invalid_status_transition'];
    }

    return [200, null];
}

test('AC-SEC-06-01, AC-SEC-08-01: every role x action x status answers 404, 403, 409 or 200 as the contract orders them, and a refused request writes nothing', function (string $role, string $status, string $whose): void {
    $browser = SignedIn::as($this, $this->a, $role);
    $mine = $role === 'technician' ? $this->tech : $this->tech2;
    $technician = $whose === 'own' ? $mine : $this->tech2;
    $shared = permsOrder($this, $status, $role === 'technician' && $whose === 'other' ? $this->tech2 : $technician);
    // the technician sees an order only when it is his (an `open` order has no technician, so it is nobody's)
    $visible = $role !== 'technician' || ($whose === 'own' && $status !== 'open');
    $before = $this->a->run(fn () => [WorkOrder::query()->whereKey($shared)->first()->only(['status', 'technician_id']), WorkOrderStatusHistory::query()->where('work_order_id', $shared)->count()]);
    $refusals = 0;

    foreach (Workflow::actions() as $action) {
        [$expected, $code] = permsExpected($role, $visible, $action, $status);
        $id = $expected === 200 ? permsOrder($this, $status, $technician) : $shared;

        $response = $browser->post("/api/v1/work-orders/$id/transitions", Flow::body($action, $status, $this->tech));

        expect($response->getStatusCode())->toBe($expected, "$role $action in $status ($whose)");
        if ($code !== null) {
            $response->assertJsonPath('code', $code);
            OpenApiContract::assertOperation($response, 'transitionWorkOrder', $expected);
            $refusals++;
        } else {
            OpenApiContract::assertOperation($response, 'transitionWorkOrder', 200);
        }
    }

    expect($this->a->run(fn () => [WorkOrder::query()->whereKey($shared)->first()->only(['status', 'technician_id']), WorkOrderStatusHistory::query()->where('work_order_id', $shared)->count()]))->toBe($before)
        ->and($refusals)->toBeGreaterThan(0);
})->with(function () {
    foreach (['owner', 'administrator', 'dispatcher'] as $role) {
        foreach (WorkOrderStatuses::ALL as $status) {
            yield "$role in $status" => [$role, $status, 'own'];
        }
    }
    foreach (WorkOrderStatuses::ALL as $status) {
        yield "technician, his order in $status" => ['technician', $status, 'own'];
        yield "technician, the order of another in $status" => ['technician', $status, 'other'];
    }
});

test('AC-SEC-06-01 and AC-WO-14-02: for the Technician an order that is not his is the same 404 as one that does not exist, of another company or malformed, whatever the action', function (): void {
    $browser = SignedIn::as($this, $this->a, 'technician');
    $alien = Flow::order($this->a, $this->fx, 'assigned', $this->tech2);
    $open = Flow::order($this->a, $this->fx, 'open');
    $fxB = Orders::fixtures($this->b);
    $inB = Flow::order($this->b, $fxB, 'open');
    $answers = [];

    foreach ([$alien, $open, $inB, '00000000-0000-7000-8000-000000000000', 'not-a-uuid'] as $target) {
        foreach (['start', 'pause', 'resume', 'complete', 'assign', 'close', 'cancel'] as $action) {
            $response = $browser->post("/api/v1/work-orders/$target/transitions", Flow::body($action, 'assigned', $this->tech));
            $response->assertNotFound();
            OpenApiContract::assertOperation($response, 'transitionWorkOrder', 404);
            $answers[] = [$response->json('code'), $response->json('title'), $response->json('detail')];
        }
    }

    expect(array_unique($answers, SORT_REGULAR))->toHaveCount(1);
});

test('AC-WO-08-02: the Technician cannot assign an order to himself: an order that is already his is a 403, an open one (not his, so invisible) a 404', function (): void {
    $browser = SignedIn::as($this, $this->a, 'technician');
    $mine = Flow::order($this->a, $this->fx, 'assigned', $this->tech);
    $open = Flow::order($this->a, $this->fx, 'open');

    $browser->post("/api/v1/work-orders/$mine/transitions", Flow::body('assign', 'assigned', $this->tech))->assertForbidden();
    $browser->post("/api/v1/work-orders/$open/transitions", Flow::body('assign', 'open', $this->tech))->assertNotFound();
});

test('US-SEC-08 and BR-PER-09: reassign and reschedule are the office\'s: the route answers 403 to the Technician, whose own order or another\'s', function (): void {
    $browser = SignedIn::as($this, $this->a, 'technician');
    $mine = Flow::order($this->a, $this->fx, 'scheduled', $this->tech);

    foreach ([$mine, Flow::order($this->a, $this->fx, 'scheduled', $this->tech2)] as $id) {
        $browser->post("/api/v1/work-orders/$id/reassign", ['expected_status' => 'scheduled', 'technician_id' => $this->tech2, 'reason' => 'Troca.'])->assertForbidden();
        $browser->post("/api/v1/work-orders/$id/reschedule", ['expected_status' => 'scheduled', 'scheduled_at' => now()->addDays(3)->utc()->format('Y-m-d\TH:i:s\Z'), 'reason' => 'Troca.'])->assertForbidden();
    }
    expect($this->a->run(fn () => WorkOrder::query()->whereKey($mine)->value('technician_id')))->toBe($this->tech);
});

test('BR-WO-T09: the second permission of T09 (schedule.manage together with work_orders.assign) is asked by the Action too: a role with the first and not the second is refused in T09 and accepted in T04', function (): void {
    $scheduled = Flow::order($this->a, $this->fx, 'scheduled', $this->tech);
    $assigned = Flow::order($this->a, $this->fx, 'assigned', $this->tech);
    $user = $this->a->addMember('dispatcher');
    $checker = app(PermissionChecker::class);

    // a role that the five of the matrix do not have: `work_orders.assign` and no `schedule.manage` (the cache of the grants is where the checker reads them)
    $property = new ReflectionProperty($checker, 'grants');
    $property->setValue($checker, [$this->a->id().'|dispatcher' => ['work_orders.view' => 'all', 'work_orders.assign' => 'all', 'work_orders.update_status' => 'all']]);
    $run = fn (string $order): mixed => app(TenantContext::class)->run($this->a->id(), function () use ($order, $user): mixed {
        $status = (string) WorkOrder::query()->whereKey($order)->value('status');
        try {
            return app(TransitionWorkOrder::class)->handle($user, $order, 'unassign', Flow::body('unassign', $status, $this->tech))->status;
        } catch (ProblemException $e) {
            return $e->problemCode;
        }
    }, (string) $user->getKey(), 'dispatcher');

    try {
        // T04 needs only work_orders.assign; T09 also needs schedule.manage, which only the status shows
        expect($run($assigned))->toBe('open')
            ->and($run($scheduled))->toBe('forbidden')
            ->and($this->a->run(fn () => WorkOrder::query()->whereKey($scheduled)->value('status')))->toBe('scheduled');
    } finally {
        $checker->flush();
    }
});

test('the Technician who is no longer the one of the order loses it at once: the same start that worked is a 404 after the reassignment (AC-SEC-06-02)', function (): void {
    $browser = SignedIn::as($this, $this->a, 'technician');
    $id = Flow::order($this->a, $this->fx, 'assigned', $this->tech);

    expect($browser->get("/api/v1/work-orders/$id")->getStatusCode())->toBe(200);
    Flow::reassign($this->a, $id, $this->tech2);

    $browser->post("/api/v1/work-orders/$id/transitions", Flow::body('start', 'assigned', $this->tech))->assertNotFound();
    $browser->get("/api/v1/work-orders/$id")->assertNotFound();
});
