<?php

use App\Modules\WorkOrders\Models\WorkOrder;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Testing\TestResponse;
use Tests\Support\Browser;
use Tests\Support\Flow;
use Tests\Support\OpenApiContract;
use Tests\Support\Orders;
use Tests\Support\ResetValkey;
use Tests\Support\SignedIn;
use Tests\Support\Tenants;

// US-DSH-01 to US-DSH-05 and US-WO-35 (the @mvp scenarios AC-DSH-01-01 to AC-DSH-05-03 and AC-WO-35-01), BR-DASH-00 to 04, BR-DASH-11, BR-WO-14, BR-PER-04,
// BR-PER-07, BR-TEN-04: the numbers of `GET /dashboard`, each role, the period in the time zone of the company, the filters, the neighbour company. The cache and
// its invalidation are in DashboardCacheTest, the plans at volume in DashboardPlanTest.

uses(DatabaseTransactions::class);

beforeEach(function (): void {
    ResetValkey::sessionsAndLimits();
    Redis::connection('cache')->flushdb();
    config(['serviceflow.rate_limits.api_authenticated_per_user_per_minute' => 1000000]);
    $this->a = Tenants::create('Empresa A');
    $this->b = Tenants::create('Empresa B');
    $this->fx = Orders::fixtures($this->a);
    $this->fxB = Orders::fixtures($this->b);
    $this->tech = Orders::technician($this->a);
    $this->other = Orders::otherTechnician($this->a);
    $this->disp = SignedIn::as($this, $this->a, 'dispatcher');
    $this->techUser = SignedIn::as($this, $this->a, 'technician');
    // everybody signs in before the clock is frozen (a frozen clock and a new session do not go together)
    $this->admin = SignedIn::as($this, $this->a, 'administrator');
    $this->ownerA = SignedIn::as($this, $this->a, 'owner');
    $this->customerA = SignedIn::as($this, $this->a, 'customer');
    $this->dispB = SignedIn::as($this, $this->b, 'dispatcher');
});

afterEach(function (): void {
    Carbon::setTestNow();
    CarbonImmutable::setTestNow();
});

/** The panel as the browser asks for it, checked against the contract on a 200. */
function dash(Browser $browser, string $query = ''): TestResponse
{
    $response = $browser->get('/api/v1/dashboard'.($query === '' ? '' : "?$query"));
    if ($response->status() === 200) {
        OpenApiContract::assertOperation($response, 'getDashboard');
    }

    return $response;
}

function freeze(string $instant = '2026-12-18 12:00:00'): CarbonImmutable
{
    $now = CarbonImmutable::parse($instant, 'UTC');
    Carbon::setTestNow($now);
    CarbonImmutable::setTestNow($now);

    return $now;
}

/** The contexts of AC-DSH-01-01: 2 open, 1 assigned, 1 scheduled, 2 in progress, 1 waiting, 3 completed this month, 1 closed this month, 1 cancelled. */
function dashboardMonth(object $t): void
{
    $now = CarbonImmutable::now();
    foreach ([['open', 2], ['assigned', 1], ['scheduled', 1], ['in_progress', 2], ['waiting', 1]] as [$status, $count]) {
        for ($i = 0; $i < $count; $i++) {
            Orders::inStatus($t->a, $t->fx, $status, $status === 'open' ? null : $t->tech);
        }
    }
    foreach (['completed', 'completed', 'completed', 'closed'] as $status) {
        Orders::inStatus($t->a, $t->fx, $status, $t->tech, ['completed_at' => $now->subDays(2)]);
    }
    Orders::inStatus($t->a, $t->fx, 'cancelled');
}

test('AC-DSH-01-01: open and in progress, with the detail by status, the active bars, and the shape of the contract', function (): void {
    freeze();
    dashboardMonth($this);

    $response = dash($this->disp);

    $response->assertOk();
    expect($response->json('data.scope'))->toBe('company')
        ->and($response->json('data.open'))->toBe(['total' => 4, 'by_status' => ['open' => 2, 'assigned' => 1, 'scheduled' => 1]])
        ->and($response->json('data.in_progress'))->toBe(['total' => 3, 'by_status' => ['in_progress' => 2, 'waiting' => 1]])
        ->and($response->json('data.active_by_status'))->toBe(['open' => 2, 'assigned' => 1, 'scheduled' => 1, 'in_progress' => 2, 'waiting' => 1])
        ->and($response->json('data.generated_at'))->toBe('2026-12-18T12:00:00Z');
});

test('AC-DSH-01-02: the Owner, the Administrator and the Dispatcher get the same numbers; the Customer is 403 and no session is 401', function (): void {
    freeze();
    dashboardMonth($this);

    $expected = dash($this->disp)->json('data');
    foreach ([$this->ownerA, $this->admin] as $other) {
        expect(dash($other)->json('data'))->toBe($expected);
    }

    $customer = $this->customerA;
    $customer->get('/api/v1/dashboard')->assertForbidden()->assertJsonPath('code', 'forbidden');
    (new Browser($this))->get('/api/v1/dashboard')->assertUnauthorized();
});

test('AC-DSH-02-01: completed in the period are the completed and the closed of the period, and a reopened order does not count until it is completed again', function (): void {
    $now = freeze();
    dashboardMonth($this);
    // out of the period (before the first day of the month) and out by status
    Orders::inStatus($this->a, $this->fx, 'completed', $this->tech, ['completed_at' => $now->subMonths(2)]);

    $response = dash($this->disp);
    expect($response->json('data.completed.total'))->toBe(4)
        ->and($response->json('data.period'))->toBe(['from' => '2026-12-01', 'to' => '2026-12-18', 'timezone' => 'America/Sao_Paulo']);

    // T18: the reopened order leaves the count at once (the cache of the company is retired by the change)
    $id = Flow::order($this->a, $this->fx, 'completed', $this->tech);
    expect(dash($this->disp)->json('data.completed.total'))->toBe(5);
    Flow::do($this->a, $id, 'reopen');
    expect(dash($this->disp)->json('data.completed.total'))->toBe(4);
    Flow::do($this->a, $id, 'complete');
    expect(dash($this->disp)->json('data.completed.total'))->toBe(5);
});

test('AC-DSH-02-02: the period is in dates of the company, the day starts at its midnight, and more than 366 days is 422', function (): void {
    freeze('2026-12-18 12:00:00');
    // 02:30 UTC of the 1st is 23:30 of the day before in America/Sao_Paulo (UTC-3)
    $late = Orders::inStatus($this->a, $this->fx, 'completed', $this->tech, ['completed_at' => CarbonImmutable::parse('2026-12-01 02:30:00', 'UTC')]);
    // the exact edges of 2026-12-01 in the company: 03:00 UTC (in), 02:59:59.999999 UTC (out); the end is exclusive: 2026-12-18 + 1 day 03:00 UTC
    Orders::inStatus($this->a, $this->fx, 'completed', $this->tech, ['completed_at' => CarbonImmutable::parse('2026-12-01 03:00:00', 'UTC')]);
    Orders::inStatus($this->a, $this->fx, 'completed', $this->tech, ['completed_at' => CarbonImmutable::parse('2026-12-01 02:59:59.999999', 'UTC')]);
    Orders::inStatus($this->a, $this->fx, 'completed', $this->tech, ['completed_at' => CarbonImmutable::parse('2026-12-19 02:59:59', 'UTC')]);
    Orders::inStatus($this->a, $this->fx, 'completed', $this->tech, ['completed_at' => CarbonImmutable::parse('2026-12-19 03:00:00', 'UTC')]);

    expect($late)->toBeString()
        ->and(dash($this->disp, 'from=2026-12-01&to=2026-12-18')->json('data.completed.total'))->toBe(2)
        ->and(dash($this->disp, 'from=2026-11-30&to=2026-12-01')->json('data.completed.total'))->toBe(3)
        ->and(dash($this->disp, 'from=2026-12-18&to=2026-12-18')->json('data.completed.total'))->toBe(1);

    // 366 days counted on both ends are allowed (2026-01-01 to 2027-01-01), the 367th is not
    dash($this->disp, 'from=2026-01-01&to=2027-01-01')->assertOk();
    dash($this->disp, 'from=2026-01-01&to=2027-01-02')->assertStatus(422)->assertJsonPath('errors.to.0.code', 'out_of_range');
    dash($this->disp, 'from=2025-12-31&to=2026-12-31')->assertOk();
    dash($this->disp, 'from=2025-12-30&to=2026-12-31')->assertStatus(422)->assertJsonPath('errors.to.0.code', 'out_of_range');
    dash($this->disp, 'from=2026-12-10&to=2026-12-09')->assertStatus(422)->assertJsonPath('errors.to.0.code', 'out_of_range');
    // `from` after today, with the default `to` (today)
    dash($this->disp, 'from=2026-12-19')->assertStatus(422)->assertJsonPath('errors.from.0.code', 'out_of_range');
});

test('BR-DASH-00 b: the period ignores the open orders (a snapshot) and the filters of the date are validated like the rest', function (): void {
    freeze();
    Orders::inStatus($this->a, $this->fx, 'open');
    Orders::inStatus($this->a, $this->fx, 'in_progress', $this->tech);

    $old = dash($this->disp, 'from=2020-01-01&to=2020-01-31')->json('data');
    expect($old['open']['total'])->toBe(1)->and($old['in_progress']['total'])->toBe(1)->and($old['completed']['total'])->toBe(0);

    foreach (['from=2026-02-30', 'from=18/12/2026', 'to=hoje', 'from=1999-12-31', 'to=2101-01-01', 'from[]=2026-12-01', 'priority=urgente', 'priority=low,low', 'technician_id=abc', 'service_id=1'] as $bad) {
        dash($this->disp, $bad)->assertStatus(422);
    }
});

test('a NUL byte, bytes that are not UTF-8 and a list where a text is expected in the query are a 422 on the field, never a 500', function (): void {
    $failures = [];
    foreach (['from=2026-12%0001', 'to=%FF', 'priority=ur%00gent', 'priority=%FF', 'technician_id=a%00b', 'service_id=%FF', 'from[]=2026-12-01', 'to[a]=1', 'priority[]=low'] as $bad) {
        $failures[$bad] = $this->disp->get("/api/v1/dashboard?$bad")->status();
    }
    expect(array_filter($failures, fn (int $status): bool => $status !== 422))->toBe([]);
});

test('AC-DSH-03-01 and AC-WO-35-01: overdue is the definition of BR-WO-14 on the manual deadline, at 12:00 UTC the table of the scenario holds, and the list and the detail say the same', function (): void {
    $now = freeze('2026-12-18 12:00:00');
    $created = $now->subDays(3);
    $cases = [
        // [status, due_at, overdue]
        ['open', '2026-12-18 11:59:00', true],
        ['in_progress', '2026-12-18 11:59:00', true],
        ['waiting', '2026-12-18 11:00:00', true],
        ['assigned', '2026-12-18 12:00:00', false],
        ['scheduled', '2026-12-18 12:01:00', false],
        ['open', null, false],
        ['completed', '2026-12-18 11:00:00', false],
        ['closed', '2026-12-18 11:00:00', false],
        ['cancelled', '2026-12-18 11:00:00', false],
    ];
    $ids = [];
    foreach ($cases as [$status, $due, $overdue]) {
        $id = Orders::inStatus($this->a, $this->fx, $status, in_array($status, ['open', 'cancelled'], true) ? null : $this->tech, [
            'created_at' => $created, 'due_at' => $due === null ? null : CarbonImmutable::parse($due, 'UTC'),
            ...(in_array($status, ['completed', 'closed'], true) ? ['completed_at' => $now->subHours(5)] : []),
        ]);
        $ids[$id] = $overdue;
    }
    $overdueIds = array_keys(array_filter($ids));

    $response = dash($this->disp);
    expect($response->json('data.overdue.total'))->toBe(3)
        ->and($response->json('data.overdue.without_due_date_total'))->toBe(1)
        // the longest first: 11:00 (waiting), then the two of 11:59 (the older number first)
        ->and(array_column($response->json('data.overdue.longest_overdue'), 'overdue_minutes'))->toBe([60, 1, 1])
        ->and(array_column($response->json('data.overdue.longest_overdue'), 'customer_name'))->each->toBe('Condomínio Aurora');

    // ONE rule: the flag of the list and of the detail, and the tab "Atrasadas", name the same orders
    $list = $this->disp->get('/api/v1/work-orders?per_page=100');
    $flagged = collect($list->json('data'))->where('is_overdue', true)->pluck('id')->sort()->values()->all();
    $tab = collect($this->disp->get('/api/v1/work-orders?view=overdue&per_page=100')->json('data'))->pluck('id')->sort()->values()->all();
    sort($overdueIds);
    expect($flagged)->toBe($overdueIds)->and($tab)->toBe($overdueIds);
    foreach ($ids as $id => $overdue) {
        expect($this->disp->get("/api/v1/work-orders/$id")->json('data.is_overdue'))->toBe($overdue);
    }
    // the cell "sem prazo" is the tab "Sem prazo"
    expect($this->disp->get('/api/v1/work-orders?view=no_due_date')->json('meta.total'))->toBe(1);
});

test('the overdue order of exactly the same instant is not overdue, and one microsecond later it is', function (): void {
    $now = freeze('2026-12-18 12:00:00');
    Orders::inStatus($this->a, $this->fx, 'open', null, ['created_at' => $now->subDay(), 'due_at' => $now]);
    expect(dash($this->disp)->json('data.overdue.total'))->toBe(0);

    // a second later the same order is overdue (the cache of 60 s is for the same minute: the key is the same, so a new instant needs a new answer)
    Redis::connection('cache')->flushdb();
    freeze('2026-12-18 12:00:01');
    expect(dash($this->disp)->json('data.overdue.total'))->toBe(1);
});

test('the five that are overdue for the longest, no more, with the customer, the deadline and the minutes', function (): void {
    $now = freeze();
    $ids = [];
    foreach ([30, 10, 50, 20, 40, 60, 5] as $hours) {
        $ids[$hours] = Orders::inStatus($this->a, $this->fx, 'open', null, ['created_at' => $now->subDays(10), 'due_at' => $now->subHours($hours)]);
    }

    $data = dash($this->disp)->json('data.overdue');

    expect($data['total'])->toBe(7)
        ->and(array_column($data['longest_overdue'], 'id'))->toBe([$ids[60], $ids[50], $ids[40], $ids[30], $ids[20]])
        ->and(array_column($data['longest_overdue'], 'overdue_minutes'))->toBe([3600, 3000, 2400, 1800, 1200])
        ->and($data['longest_overdue'][0]['due_at'])->toBe('2026-12-16T00:00:00Z')
        ->and($data['longest_overdue'][0]['number'])->toStartWith('OS-');
});

test('AC-DSH-03-02: three active orders without a deadline are counted apart and nothing is overdue', function (): void {
    freeze();
    Orders::inStatus($this->a, $this->fx, 'open');
    Orders::inStatus($this->a, $this->fx, 'assigned', $this->tech);
    Orders::inStatus($this->a, $this->fx, 'waiting', $this->tech);
    Orders::inStatus($this->a, $this->fx, 'completed', $this->tech);

    $data = dash($this->disp)->json('data.overdue');

    expect($data)->toBe(['total' => 0, 'without_due_date_total' => 3, 'longest_overdue' => []]);
});

test('AC-DSH-04-01: the Technician sees only his own orders, with the open ones as assigned and scheduled, and nothing that is money', function (): void {
    $now = freeze();
    Orders::inStatus($this->a, $this->fx, 'assigned', $this->tech);
    Orders::inStatus($this->a, $this->fx, 'scheduled', $this->tech);
    Orders::inStatus($this->a, $this->fx, 'in_progress', $this->tech);
    Orders::inStatus($this->a, $this->fx, 'completed', $this->tech, ['completed_at' => $now->subDay()]);
    Orders::inStatus($this->a, $this->fx, 'in_progress', $this->tech, ['created_at' => $now->subDays(4), 'due_at' => $now->subDays(2)]);
    // the colleague's orders and the ones nobody has
    foreach (['assigned', 'scheduled', 'scheduled', 'in_progress', 'waiting', 'completed'] as $status) {
        Orders::inStatus($this->a, $this->fx, $status, $this->other, ['created_at' => $now->subDays(4), 'due_at' => $now->subDays(1), 'completed_at' => $status === 'completed' ? $now->subDay() : null]);
    }
    Orders::inStatus($this->a, $this->fx, 'open', null, ['created_at' => $now->subDays(4), 'due_at' => $now->subDays(1)]);
    Orders::inStatus($this->a, $this->fx, 'open');

    $own = dash($this->techUser);

    $own->assertOk();
    expect($own->json('data.scope'))->toBe('own')
        ->and($own->json('data.open'))->toBe(['total' => 2, 'by_status' => ['open' => 0, 'assigned' => 1, 'scheduled' => 1]])
        ->and($own->json('data.in_progress'))->toBe(['total' => 2, 'by_status' => ['in_progress' => 2, 'waiting' => 0]])
        ->and($own->json('data.completed.total'))->toBe(1)
        ->and($own->json('data.overdue.total'))->toBe(1)
        ->and($own->json('data.overdue.without_due_date_total'))->toBe(3)
        ->and($own->json('data.overdue.longest_overdue'))->toHaveCount(1)
        ->and($own->json('data.overdue.longest_overdue.0.overdue_minutes'))->toBe(2880);

    // the same data, another role, other numbers (US-DSH-04: "mesmos dados, papéis distintos")
    $office = dash($this->disp)->json('data');
    expect($office['scope'])->toBe('company')->and($office['open']['total'])->toBe(7)->and($office['overdue']['total'])->toBe(7);

    // BR-PER-07: no value of money anywhere in the answer
    expect(json_encode($own->json('data')))->not->toMatch('/"[a-z_]*(price|cost|amount|currency|revenue|valor|preco)[a-z_]*":/i');
});

test('US-DSH-04: the Technician has no technician filter (403 field_forbidden), the others of the office have it', function (): void {
    freeze();
    Orders::inStatus($this->a, $this->fx, 'scheduled', $this->tech);
    Orders::inStatus($this->a, $this->fx, 'scheduled', $this->other);

    dash($this->techUser, "technician_id={$this->tech}")->assertForbidden()->assertJsonPath('code', 'field_forbidden');
    dash($this->techUser, "technician_id={$this->other}")->assertForbidden()->assertJsonPath('code', 'field_forbidden');
    dash($this->techUser, 'technician_id=nope')->assertStatus(422);

    expect(dash($this->disp, "technician_id={$this->tech}")->json('data.open.total'))->toBe(1)
        ->and(dash($this->disp, "technician_id={$this->other}")->json('data.open.total'))->toBe(1)
        ->and(dash($this->disp)->json('data.open.total'))->toBe(2);
});

test('a technician who is reassigned loses the order in his panel at once', function (): void {
    freeze();
    $id = Orders::inStatus($this->a, $this->fx, 'scheduled', $this->tech);
    expect(dash($this->techUser)->json('data.open.total'))->toBe(1);

    Flow::reassign($this->a, $id, $this->other);

    expect(dash($this->techUser)->json('data.open.total'))->toBe(0)
        ->and(dash($this->disp, "technician_id={$this->other}")->json('data.open.total'))->toBe(1);
});

test('the filters: technician, service and priority narrow every counter, and the longest overdue, the way the list narrows', function (): void {
    $now = freeze();
    $fx2 = Orders::fixtures($this->a, ' Dois');
    $make = fn (array $fx, string $status, ?string $tech, string $priority) => Orders::inStatus($this->a, $fx, $status, $tech, ['priority' => $priority, 'created_at' => $now->subDays(5), 'due_at' => $now->subDay()]);
    $make($this->fx, 'open', null, 'low');
    $make($this->fx, 'scheduled', $this->tech, 'urgent');
    $make($this->fx, 'in_progress', $this->other, 'high');
    $make($fx2, 'waiting', $this->tech, 'urgent');
    $make($fx2, 'assigned', $this->other, 'normal');

    $total = fn (string $query): array => [dash($this->disp, $query)->json('data.open.total'), dash($this->disp, $query)->json('data.in_progress.total'), dash($this->disp, $query)->json('data.overdue.total')];

    expect($total(''))->toBe([3, 2, 5])
        ->and($total("service_id={$this->fx['service']}"))->toBe([2, 1, 3])
        ->and($total("service_id={$fx2['service']}"))->toBe([1, 1, 2])
        ->and($total("technician_id={$this->tech}"))->toBe([1, 1, 2])
        ->and($total('priority=urgent'))->toBe([1, 1, 2])
        ->and($total('priority=urgent,high'))->toBe([1, 2, 3])
        ->and($total("technician_id={$this->tech}&service_id={$fx2['service']}&priority=urgent"))->toBe([0, 1, 1]);

    // the list the cell opens, with the same filters, counts the same overdue orders
    expect($this->disp->get("/api/v1/work-orders?view=overdue&priority=urgent,high&service_id={$this->fx['service']}")->json('meta.total'))
        ->toBe(dash($this->disp, "priority=urgent,high&service_id={$this->fx['service']}")->json('data.overdue.total'));
    expect(array_column(dash($this->disp, 'priority=low')->json('data.overdue.longest_overdue'), 'customer_name'))->toHaveCount(1);
});

test('BR-TEN-04 and ISO: the neighbour company is never counted, and its technician or service in a filter is only an empty panel', function (): void {
    freeze();
    $techB = Orders::technician($this->b);
    foreach (['open', 'scheduled', 'in_progress', 'completed'] as $status) {
        Orders::inStatus($this->b, $this->fxB, $status, $status === 'open' ? null : $techB, ['created_at' => CarbonImmutable::now()->subDays(3), 'due_at' => CarbonImmutable::now()->subDay(), 'completed_at' => $status === 'completed' ? CarbonImmutable::now()->subHour() : null]);
    }
    Orders::inStatus($this->a, $this->fx, 'open');

    $a = dash($this->disp)->json('data');
    expect($a['open']['total'])->toBe(1)->and($a['in_progress']['total'])->toBe(0)->and($a['completed']['total'])->toBe(0)->and($a['overdue'])->toBe(['total' => 0, 'without_due_date_total' => 1, 'longest_overdue' => []]);

    $b = dash($this->dispB)->json('data');
    expect($b['open']['total'])->toBe(2)->and($b['completed']['total'])->toBe(1)->and($b['overdue']['total'])->toBe(3);

    // an id of the other company in a filter is an empty panel, as it is an empty list (no 404, nothing learned)
    $foreign = dash($this->disp, "technician_id=$techB&service_id={$this->fxB['service']}")->json('data');
    expect($foreign['open']['total'])->toBe(0)->and($foreign['overdue']['longest_overdue'])->toBe([]);
});

test('AC-DSH-05-02 and BR-DASH-00 f: a company without orders has zeros and an empty list, never a null count', function (): void {
    freeze();

    $data = dash($this->disp)->json('data');

    expect($data['open'])->toBe(['total' => 0, 'by_status' => ['open' => 0, 'assigned' => 0, 'scheduled' => 0]])
        ->and($data['in_progress']['total'])->toBe(0)
        ->and($data['completed'])->toBe(['total' => 0])
        ->and($data['overdue'])->toBe(['total' => 0, 'without_due_date_total' => 0, 'longest_overdue' => []])
        ->and(dash($this->techUser)->json('data.open.total'))->toBe(0);
});

test('BR-DASH-12: the number of queries does not grow with the orders', function (): void {
    freeze();
    $queries = function (): int {
        Redis::connection('cache')->flushdb();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->disp->get('/api/v1/dashboard')->assertOk();
        $count = count(DB::getQueryLog());
        DB::disableQueryLog();

        return $count;
    };

    Orders::inStatus($this->a, $this->fx, 'open', null, ['created_at' => CarbonImmutable::now()->subDays(3), 'due_at' => CarbonImmutable::now()->subDay()]);
    $few = $queries();
    for ($i = 0; $i < 12; $i++) {
        Orders::inStatus($this->a, $this->fx, ['open', 'scheduled', 'in_progress', 'waiting'][$i % 4], $i % 4 === 0 ? null : $this->tech, ['created_at' => CarbonImmutable::now()->subDays(3), 'due_at' => CarbonImmutable::now()->subDay()]);
    }
    $many = $queries();

    expect($many)->toBe($few)->and($few)->toBeLessThanOrEqual(13);
});

test('the panel is read-only: it writes no order, no audit event and no idempotency key', function (): void {
    freeze();
    Orders::inStatus($this->a, $this->fx, 'open');
    $before = $this->a->run(fn () => [WorkOrder::query()->count(), DB::table('audit_logs')->count()]);

    dash($this->disp);
    dash($this->techUser);

    expect($this->a->run(fn () => [WorkOrder::query()->count(), DB::table('audit_logs')->count()]))->toBe($before);
});
