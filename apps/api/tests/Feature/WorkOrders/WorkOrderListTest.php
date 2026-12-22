<?php

use App\Modules\Customers\Models\Customer;
use App\Modules\Identity\Models\CompanyUser;
use App\Modules\Identity\Models\User;
use App\Modules\WorkOrders\Models\WorkOrder;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\Flow;
use Tests\Support\OpenApiContract;
use Tests\Support\Orders;
use Tests\Support\ResetValkey;
use Tests\Support\SignedIn;
use Tests\Support\Tenants;

// US-WO-03 (AC-WO-03-01), US-WO-05 (AC-WO-05-01), US-WO-35 (the overdue tab, BR-WO-14), US-SCH-01 (AC-SCH-01-01), US-SEC-06 (AC-SEC-06-01, 05)
// and US-SEC-01 (AC-SEC-01-02) for `GET /work-orders`: the visibility by role in the query, the tabs, the search, the filters, the order,
// the pages, the number of queries.

uses(DatabaseTransactions::class);

beforeEach(function (): void {
    ResetValkey::sessionsAndLimits();
    config(['serviceflow.rate_limits.api_authenticated_per_user_per_minute' => 1000000]);
    $this->a = Tenants::create('Empresa A');
    $this->b = Tenants::create('Empresa B');
    $this->fx = Orders::fixtures($this->a);
    $this->fx2 = Orders::fixtures($this->a, ' Dois');
    $this->disp = SignedIn::as($this, $this->a, 'dispatcher');
    $this->techUser1 = $this->a->addMember('technician');
    $this->tech1 = Orders::technician($this->a, $this->techUser1);
    $this->techUser2 = User::factory()->create();
    $this->a->run(fn () => CompanyUser::query()->create(['user_id' => $this->techUser2->getKey(), 'role_key' => 'technician']));
    $this->tech2 = Orders::technician($this->a, $this->techUser2);
});

function numbers(TestResponse $response): array
{
    return array_column($response->json('data'), 'number');
}

/** Five orders of a known shape: the number is the position in this list, 1 to 5. */
function seedFive(object $test): array
{
    $now = now();
    $ids = [
        Orders::inStatus($test->a, $test->fx, 'open', null, ['priority' => 'low']),
        Orders::inStatus($test->a, $test->fx, 'assigned', $test->tech1, ['priority' => 'urgent', 'due_at' => $now->copy()->addDay()]),
        Orders::inStatus($test->a, $test->fx2, 'scheduled', $test->tech1, ['priority' => 'high', 'scheduled_at' => $now->copy()->addDays(3), 'due_at' => $now->copy()->addHours(2)]),
        Orders::inStatus($test->a, $test->fx2, 'in_progress', $test->tech2, ['priority' => 'normal', 'created_at' => $now->copy()->subDays(6), 'due_at' => $now->copy()->subDays(1)]),
        Orders::inStatus($test->a, $test->fx, 'completed', $test->tech2, ['priority' => 'normal', 'due_at' => $now->copy()->subDay(), 'created_at' => $now->copy()->subDays(6)]),
    ];

    return $ids;
}

test('AC-SEC-06-05: Owner, Administrator and Dispatcher see all the orders of the company, each with the technician, address, customer and service of the page', function (): void {
    seedFive($this);

    foreach (['owner', 'administrator', 'dispatcher'] as $role) {
        $response = SignedIn::as($this, $this->a, $role)->get('/api/v1/work-orders');

        $response->assertOk();
        OpenApiContract::assertOperation($response, 'listWorkOrders');
        expect($response->json('meta.total'))->toBe(5)->and(array_column($response->json('data'), 'number'))->toHaveCount(5);
    }

    $first = $this->disp->get('/api/v1/work-orders?sort=number')->json('data.1');
    expect($first['technician']['name'])->toBe($this->techUser1->name)->and($first['customer']['name'])->toBe('Condomínio Aurora')
        ->and($first['service']['name'])->toBe('Limpeza de ar-condicionado')->and($first['address']['city'])->toBe('São Paulo')
        ->and($first['allowed_actions'])->toBe(['schedule', 'unassign', 'start', 'cancel', 'reassign', 'edit', 'comment', 'attach', 'manage_attachments'])->and($first)->not->toHaveKey('description');
});

test('AC-SEC-01-02: the list, its total and its filters never include the orders of another company', function (): void {
    seedFive($this);
    $fxB = Orders::fixtures($this->b);
    $techB = Orders::technician($this->b);
    Orders::inStatus($this->b, $fxB, 'assigned', $techB);
    Orders::create($this->b, $fxB);

    expect($this->disp->get('/api/v1/work-orders')->json('meta.total'))->toBe(5)
        ->and($this->disp->get('/api/v1/work-orders?technician_id='.$techB)->json('data'))->toBe([])
        ->and($this->disp->get('/api/v1/work-orders?customer_id='.$fxB['customer'])->assertOk()->json('data'))->toBe([])
        ->and($this->disp->get('/api/v1/work-orders?service_id='.$fxB['service'])->assertOk()->json('meta.total'))->toBe(0)
        ->and($this->disp->get('/api/v1/work-orders?search=Aurora')->json('meta.total'))->toBe(5);
    // a filter by an id of the other company is a list that is empty, indistinguishable from an id that does not exist (ISO-30)
    $unknown = $this->disp->get('/api/v1/work-orders?technician_id='.Str::uuid());
    $foreign = $this->disp->get('/api/v1/work-orders?technician_id='.$techB);
    expect($foreign->json('data'))->toBe([])->and([$foreign->json('data'), $foreign->json('meta')])->toEqual([$unknown->json('data'), $unknown->json('meta')]);
});

test('AC-WO-03-01: filters combined and the order by priority put the urgent first; the answer is paged', function (): void {
    seedFive($this);

    $byPriority = $this->disp->get('/api/v1/work-orders?sort=-priority');
    expect(array_column($byPriority->json('data'), 'priority'))->toBe(['urgent', 'high', 'normal', 'normal', 'low']);

    $filtered = $this->disp->get('/api/v1/work-orders?status=assigned,scheduled&technician_id='.$this->tech1.'&sort=-priority');
    expect(array_column($filtered->json('data'), 'status'))->toBe(['assigned', 'scheduled'])
        ->and(array_column($filtered->json('data'), 'priority'))->toBe(['urgent', 'high']);

    expect($this->disp->get('/api/v1/work-orders?priority=high,urgent')->json('meta.total'))->toBe(2)
        ->and($this->disp->get('/api/v1/work-orders?customer_id='.$this->fx2['customer'])->json('meta.total'))->toBe(2)
        ->and($this->disp->get('/api/v1/work-orders?service_id='.$this->fx['service'])->json('meta.total'))->toBe(3);

    $page = $this->disp->get('/api/v1/work-orders?per_page=2&page=2&sort=number');
    expect($page->json('meta'))->toBe(['page' => 2, 'per_page' => 2, 'total' => 5, 'last_page' => 3, 'from' => 3, 'to' => 4])
        ->and($page->json('links.prev'))->toContain('page=1')->and($page->json('links.next'))->toContain('page=3');
});

test('the order by number is the sequence, never the text: past 999999 the number grows a digit and still sorts last', function (): void {
    $low = Orders::create($this->a, $this->fx);
    $this->a->run(fn () => DB::update("update company_counters set last_value = 999999 where name = 'work_order'"));
    $high = Orders::create($this->a, $this->fx);

    $ascending = $this->disp->get('/api/v1/work-orders?sort=number');
    $descending = $this->disp->get('/api/v1/work-orders');

    expect(array_column($ascending->json('data'), 'id'))->toBe([$low, $high])->and(array_column($descending->json('data'), 'id'))->toBe([$high, $low])
        ->and($ascending->json('data.1.number'))->toEndWith('-1000000');
});

test('BR-WO-14 and US-WO-35: overdue is a pending status with a deadline that has passed, never closed or completed ones; the tab "no_due_date" is the pending ones with no deadline', function (): void {
    seedFive($this);
    $this->a->run(fn () => WorkOrder::query()->where('status', 'open')->update(['due_at' => null]));

    $overdue = $this->disp->get('/api/v1/work-orders?view=overdue');
    $noDue = $this->disp->get('/api/v1/work-orders?view=no_due_date');
    $all = $this->disp->get('/api/v1/work-orders?sort=number')->json('data');

    // 4 (in_progress, due yesterday) is overdue; 5 (completed, due yesterday) is not: a finished order is never overdue
    expect(array_column($overdue->json('data'), 'status'))->toBe(['in_progress'])->and($overdue->json('data.0.is_overdue'))->toBeTrue()
        ->and(array_column($noDue->json('data'), 'status'))->toBe(['open'])
        ->and(array_column($all, 'is_overdue'))->toBe([false, false, false, true, false]);
    OpenApiContract::assertOperation($overdue, 'listWorkOrders');

    // a deadline that is exactly now is not overdue yet, and one second later it is
    $this->travelTo(now());
    $id = Orders::inStatus($this->a, $this->fx, 'open', null, ['due_at' => now()->addSeconds(30)]);
    $this->travel(30)->seconds();
    expect(array_column($this->disp->get('/api/v1/work-orders?view=overdue')->json('data'), 'id'))->not->toContain($id);
    $this->travel(2)->seconds();
    expect(array_column($this->disp->get('/api/v1/work-orders?view=overdue')->json('data'), 'id'))->toContain($id);
    $this->travelBack();
});

test('the completed_late mark: an order that was completed after its deadline says so, one with no deadline has null', function (): void {
    $late = Orders::inStatus($this->a, $this->fx, 'completed', $this->tech1, ['due_at' => now()->subHours(3), 'created_at' => now()->subDays(3), 'completed_at' => now()->subHour()]);
    $onTime = Orders::inStatus($this->a, $this->fx, 'completed', $this->tech1, ['due_at' => now()->addDay(), 'completed_at' => now()->subHour()]);
    $none = Orders::inStatus($this->a, $this->fx, 'completed', $this->tech1);

    $items = collect($this->disp->get('/api/v1/work-orders')->json('data'))->keyBy('id');

    expect($items[$late]['completed_late'])->toBeTrue()->and($items[$onTime]['completed_late'])->toBeFalse()->and($items[$none]['completed_late'])->toBeNull()
        ->and($items[$late]['is_overdue'])->toBeFalse();
});

test('US-SCH-01: the date and the duration of the visit are on every row, in UTC, and the list can be ordered by the date with the unscheduled ones last', function (): void {
    seedFive($this);

    $ascending = $this->disp->get('/api/v1/work-orders?sort=scheduled_at');
    $descending = $this->disp->get('/api/v1/work-orders?sort=-scheduled_at');

    expect($ascending->json('data.0.scheduled_at'))->toMatch('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/')->and($ascending->json('data.0.estimated_duration_minutes'))->toBe(60)
        ->and(array_column($ascending->json('data'), 'scheduled_at')[1])->toBeNull()
        ->and($descending->json('data.0.scheduled_at'))->not->toBeNull()->and(array_column($descending->json('data'), 'scheduled_at')[1])->toBeNull();
});

test('the search finds an order by its whole number, by its sequence, or by a fragment of the name of the customer; a number does not search names and a name does not search numbers', function (): void {
    seedFive($this);
    $orderOfTwo = Orders::create($this->a, $this->fx2);
    $number = $this->disp->get('/api/v1/work-orders?per_page=100')->json('data.0.number');
    $seq = (int) substr($number, -6);
    $this->a->run(fn () => DB::update("update customers set name = 'Padaria Sol Nascente' where id = ?", [$this->fx2['customer']]));

    expect(numbers($this->disp->get("/api/v1/work-orders?search=$number")))->toBe([$number])
        ->and(numbers($this->disp->get('/api/v1/work-orders?search='.strtolower($number))))->toBe([$number])
        ->and(numbers($this->disp->get("/api/v1/work-orders?search=$seq")))->toBe([$number])
        ->and($this->disp->get('/api/v1/work-orders?search='.urlencode('sol nasc'))->json('meta.total'))->toBe(3)
        ->and($this->disp->get('/api/v1/work-orders?search=PADARIA')->json('meta.total'))->toBe(3)
        ->and($this->disp->get('/api/v1/work-orders?search=zzz-no-one')->json('meta.total'))->toBe(0)
        // 99999999999999999999 is the number of no order, and is not an error
        ->and($this->disp->get('/api/v1/work-orders?search=99999999999999999999')->assertOk()->json('meta.total'))->toBe(0)
        ->and($this->disp->get('/api/v1/work-orders?search=100%25')->assertOk()->json('meta.total'))->toBe(0)
        ->and($this->disp->get('/api/v1/work-orders?search='.urlencode('50_%\\'))->assertOk()->json('meta.total'))->toBe(0);
    expect($orderOfTwo)->not->toBeEmpty();
});

test('BR-WO-16 and the period of the completion: the filter is in the time zone of the company and has at most 366 days', function (): void {
    $id = Orders::inStatus($this->a, $this->fx, 'completed', $this->tech1, ['completed_at' => CarbonImmutable::parse('2026-12-10 02:30:00', 'UTC')]);

    // 02:30 UTC is still December 9th in São Paulo (UTC-3)
    expect(array_column($this->disp->get('/api/v1/work-orders?completed_from=2026-12-09&completed_to=2026-12-09')->json('data'), 'id'))->toBe([$id])
        ->and($this->disp->get('/api/v1/work-orders?completed_from=2026-12-10&completed_to=2026-12-10')->json('data'))->toBe([])
        ->and($this->disp->get('/api/v1/work-orders?completed_from=2026-01-01&completed_to=2026-12-31')->assertOk()->json('meta.total'))->toBe(1);

    $this->disp->get('/api/v1/work-orders?completed_from=2025-01-01&completed_to=2026-12-31')->assertStatus(422)->assertJsonPath('errors.completed_to.0.code', 'out_of_range');
    $this->disp->get('/api/v1/work-orders?completed_from=2026-12-10&completed_to=2026-12-01')->assertStatus(422);
});

test('AC-WO-03-01: a value outside the scale is a 422 on its own field', function (string $query, string $field): void {
    $response = $this->disp->get("/api/v1/work-orders?$query");

    $response->assertStatus(422);
    OpenApiContract::assertOperation($response, 'listWorkOrders', 422);
    expect($response->json("errors.$field"))->not->toBeNull();
})->with([
    ['status=open,done', 'status'], ['status=open,open', 'status'], ['priority=critical', 'priority'], ['technician_id=not-an-id', 'technician_id'], ['customer_id[]=1', 'customer_id'],
    ['sort=customer', 'sort'], ['sort[]=number', 'sort'], ['per_page=101', 'per_page'], ['page=0', 'page'], ['view=board', 'view'], ['view=active', 'view'], ['view=completed', 'view'],
    ['search=%00', 'search'], ['search=%ff%fe', 'search'], ['completed_from=2026-13-01', 'completed_from'], ['completed_from=1900-01-01', 'completed_from'],
]);

test('AC-WO-05-01 and AC-SEC-06-01: the Technician lists only the orders that are his now, with the tabs active and completed, and the orders of another do not appear or count', function (): void {
    seedFive($this);
    $mine = Orders::inStatus($this->a, $this->fx, 'waiting', $this->tech1);
    $done = Orders::inStatus($this->a, $this->fx, 'closed', $this->tech1);
    $cancelled = Orders::inStatus($this->a, $this->fx, 'cancelled', null);
    // `technician` of the helper is the member that owns tech1
    $browser = SignedIn::as($this, $this->a, 'technician');

    $active = $browser->get('/api/v1/work-orders');
    $finished = $browser->get('/api/v1/work-orders?view=completed');

    $active->assertOk();
    OpenApiContract::assertOperation($active, 'listWorkOrders');
    // tech1 has: assigned (2), scheduled (3), waiting (mine) active; closed (done) finished; the cancelled one is in neither tab
    expect($active->json('meta.total'))->toBe(3)->and(array_column($active->json('data'), 'status'))->toEqualCanonicalizing(['assigned', 'scheduled', 'waiting'])
        ->and(array_column($finished->json('data'), 'id'))->toBe([$done])
        ->and(array_column($active->json('data'), 'id'))->toContain($mine)->not->toContain($cancelled);
    foreach ($active->json('data') as $row) {
        expect($row['technician']['id'])->toBe($this->tech1);
    }

    // the tabs of the office are a 422 for him, and so is a search by the data of customers that he cannot read
    foreach (['all', 'overdue', 'no_due_date'] as $view) {
        $browser->get("/api/v1/work-orders?view=$view")->assertStatus(422)->assertJsonPath('errors.view.0.code', 'invalid_choice');
    }
    // an id of another technician filters nothing in: his list stays his
    expect($browser->get('/api/v1/work-orders?technician_id='.$this->tech2)->json('data'))->toBe([]);
    // a filter by the e-mail of the customer finds nothing for him (he searches the name only), and the Dispatcher finds the same orders by it
    $email = $this->a->run(fn () => Customer::query()->findOrFail($this->fx['customer'])->email);
    expect($browser->get('/api/v1/work-orders?search='.urlencode($email))->json('meta.total'))->toBe(0)
        ->and($this->disp->get('/api/v1/work-orders?search='.urlencode($email))->json('meta.total'))->toBeGreaterThan(0)
        ->and($browser->get('/api/v1/work-orders?search=Aurora')->json('meta.total'))->toBe(3);
});

test('AC-SEC-06-02: an order that is reassigned leaves the list of the technician who had it', function (): void {
    $id = Orders::inStatus($this->a, $this->fx, 'assigned', $this->tech1);
    $browser = SignedIn::as($this, $this->a, 'technician');
    expect(array_column($browser->get('/api/v1/work-orders')->json('data'), 'id'))->toBe([$id]);

    Flow::reassign($this->a, $id, $this->tech2);

    expect($browser->get('/api/v1/work-orders')->json('data'))->toBe([])->and($browser->get('/api/v1/work-orders')->json('meta.total'))->toBe(0);
});

test('AC-WO-03-01 (no N+1): the number of queries of the list does not grow with the size of the page', function (): void {
    foreach (range(1, 3) as $i) {
        Orders::inStatus($this->a, $this->fx, 'assigned', $this->tech1);
    }
    $count = function (string $query): int {
        $n = 0;
        DB::listen(function () use (&$n): void {
            $n++;
        });
        $this->disp->get("/api/v1/work-orders$query")->assertOk();

        return $n;
    };
    $small = $count('?per_page=2');
    foreach (range(1, 20) as $i) {
        Orders::inStatus($this->a, $i % 2 ? $this->fx : $this->fx2, $i % 3 ? 'assigned' : 'scheduled', $i % 2 ? $this->tech1 : $this->tech2, ['scheduled_at' => now()->addDays(2)]);
    }
    $large = $count('?per_page=25');

    expect($large)->toBe($small);
});

test('a company with no orders gets an empty page, not an error', function (): void {
    $response = SignedIn::as($this, $this->b, 'dispatcher')->get('/api/v1/work-orders');

    $response->assertOk();
    expect($response->json('data'))->toBe([])->and($response->json('meta.total'))->toBe(0)->and($response->json('meta.from'))->toBeNull();
    OpenApiContract::assertOperation($response, 'listWorkOrders');
});
