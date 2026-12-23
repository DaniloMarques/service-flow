<?php

use App\Modules\Reporting\Actions\GetDashboard;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\Browser;
use Tests\Support\Flow;
use Tests\Support\OpenApiContract;
use Tests\Support\Orders;
use Tests\Support\ResetValkey;
use Tests\Support\SignedIn;
use Tests\Support\Tenants;

// US-DSH-05 (AC-DSH-05-01), BR-DASH-00 g, BR-TEN-09, ISO-50 to ISO-52 for the panel: the answer is kept for at most 60 seconds under a key that has the company,
// the role, the scope and the filters; it never crosses a company, a role or two technicians; and every change of an order retires it.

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
    $this->dispB = SignedIn::as($this, $this->b, 'dispatcher');
    $this->admin = SignedIn::as($this, $this->a, 'administrator');
});

afterEach(function (): void {
    Carbon::setTestNow();
    CarbonImmutable::setTestNow();
    Redis::connection('cache')->flushdb();
});

function panel(Browser $browser, string $query = ''): TestResponse
{
    $response = $browser->get('/api/v1/dashboard'.($query === '' ? '' : "?$query"))->assertOk();
    OpenApiContract::assertOperation($response, 'getDashboard');

    return $response;
}

/** A row put straight into the table, with no model event: what the cache cannot know about. */
function sneakOrder(object $t, string $status = 'open'): void
{
    $now = CarbonImmutable::now();
    $t->a->run(fn () => DB::insert(
        "insert into work_orders (company_id, number_seq, number_year, customer_id, address_id, service_id, status, description, estimated_duration_minutes, created_by, created_at, updated_at, status_changed_at)
         values (?, ?, 2026, ?, ?, ?, ?, 'Inserida sem evento.', 60, ?, ?, ?, ?)",
        [$t->a->id(), random_int(800000, 899999), $t->fx['customer'], $t->fx['address'], $t->fx['service'], $status, $t->a->owner->getKey(), $now, $now, $now],
    ));
}

/** @return list<string> the keys of the dashboard in the store, without the prefix of the store */
function dashboardKeys(): array
{
    $keys = Redis::connection('cache')->keys('*dashboard*');

    // the store adds its own prefix before the key of the application (`t:{company}:g{n}:...`)
    return array_map(fn (string $key): string => 't:'.Str::after($key, 't:'), $keys);
}

test('AC-DSH-05-01: the second answer within the minute is the first one (same generated_at), even if the table changed behind its back', function (): void {
    $first = panel($this->disp)->json('data');
    sneakOrder($this);

    $second = panel($this->disp)->json('data');

    expect($second)->toBe($first)->and($second['open']['total'])->toBe(0);
});

test('BR-DASH-00 g: the answer is stored for 60 seconds and not a second more', function (): void {
    expect(GetDashboard::TTL_SECONDS)->toBe(60);
    panel($this->disp);

    $keys = dashboardKeys();
    expect($keys)->toHaveCount(1);
    $raw = Redis::connection('cache')->keys('*dashboard*')[0];
    // `keys` answers with the prefix of the connection, which `ttl` adds again
    $ttl = Redis::connection('cache')->ttl(Str::after($raw, 'serviceflow_test_'));
    expect($ttl)->toBeGreaterThan(55)->toBeLessThanOrEqual(60);
});

test('BR-TEN-09: the key starts with the company, the generation, the role and the scope; no key of the panel is without the company', function (): void {
    panel($this->disp);
    panel($this->techUser);
    panel($this->dispB);

    $keys = dashboardKeys();
    expect($keys)->toHaveCount(3);
    foreach ($keys as $key) {
        expect($key)->toMatch('/^t:[0-9a-f-]{36}:g\d+:dashboard:(administrator|dispatcher|technician|owner):(company|own):/');
    }
    expect(collect($keys)->filter(fn (string $key): bool => str_starts_with($key, 't:'.$this->a->id().':'))->count())->toBe(2)
        ->and(collect($keys)->filter(fn (string $key): bool => str_starts_with($key, 't:'.$this->b->id().':'))->count())->toBe(1);
});

test('AC-DSH-05-01: the Dispatcher and the Technician of the same company, the same minute, the same filters, each get the answer of his scope', function (): void {
    Orders::inStatus($this->a, $this->fx, 'scheduled', $this->tech);
    Orders::inStatus($this->a, $this->fx, 'scheduled', $this->other);
    Orders::inStatus($this->a, $this->fx, 'open');

    $office = panel($this->disp)->json('data');
    $field = panel($this->techUser)->json('data');
    // and the other way round, from a warm cache
    $office2 = panel($this->disp)->json('data');
    $field2 = panel($this->techUser)->json('data');

    expect($office['scope'])->toBe('company')->and($office['open']['total'])->toBe(3)
        ->and($field['scope'])->toBe('own')->and($field['open']['total'])->toBe(1)
        ->and($office2)->toBe($office)->and($field2)->toBe($field);
});

test('two technicians of the same company never share an answer', function (): void {
    Orders::inStatus($this->a, $this->fx, 'scheduled', $this->tech);
    Orders::inStatus($this->a, $this->fx, 'scheduled', $this->other);
    Orders::inStatus($this->a, $this->fx, 'scheduled', $this->other);

    $second = SignedIn::as($this, $this->a, 'technician');
    // `addMember` gives the role ONE user: the second technician of the company is the one of the profile `other`
    $otherUser = $this->a->run(fn () => DB::table('technicians')->where('id', $this->other)->value('user_id'));
    $browser = new Browser($this);
    $browser->login(DB::table('users')->where('id', $otherUser)->value('email'), 'password')->assertOk();

    $mine = panel($this->techUser)->json('data');
    $his = panel($browser)->json('data');

    expect($second)->not->toBeNull()
        ->and($mine['open']['total'])->toBe(1)->and($his['open']['total'])->toBe(2)
        ->and(dashboardKeys())->toHaveCount(2);
});

test('ISO-50: company B never reads what company A cached, with the same filters at the same minute', function (): void {
    Orders::inStatus($this->a, $this->fx, 'open');
    Orders::inStatus($this->a, $this->fx, 'open');
    Orders::inStatus($this->b, $this->fxB, 'open');

    expect(panel($this->disp)->json('data.open.total'))->toBe(2)
        ->and(panel($this->dispB)->json('data.open.total'))->toBe(1)
        ->and(panel($this->disp)->json('data.open.total'))->toBe(2)
        ->and(panel($this->dispB)->json('data.open.total'))->toBe(1);
});

test('the filters are part of the key: another filter is another answer', function (): void {
    Orders::inStatus($this->a, $this->fx, 'scheduled', $this->tech, ['priority' => 'urgent']);
    Orders::inStatus($this->a, $this->fx, 'scheduled', $this->other, ['priority' => 'low']);

    expect(panel($this->disp)->json('data.open.total'))->toBe(2)
        ->and(panel($this->disp, 'priority=urgent')->json('data.open.total'))->toBe(1)
        ->and(panel($this->disp, "technician_id={$this->other}")->json('data.open.total'))->toBe(1)
        ->and(panel($this->disp, 'priority=urgent')->json('data.open.total'))->toBe(1)
        // the same filters in another order are the same key
        ->and(panel($this->disp, 'priority=urgent,low')->json('generated_at'))->toBe(panel($this->disp, 'priority=low,urgent')->json('generated_at'))
        ->and(dashboardKeys())->toHaveCount(4);
});

test('the period is part of the key, and the default period of another day is another key', function (): void {
    $now = CarbonImmutable::parse('2026-12-18 12:00:00', 'UTC');
    Orders::inStatus($this->a, $this->fx, 'completed', $this->tech, ['completed_at' => CarbonImmutable::parse('2026-12-18 02:00:00', 'UTC')]);
    Carbon::setTestNow($now);
    CarbonImmutable::setTestNow($now);

    expect(panel($this->disp, 'from=2026-12-18&to=2026-12-18')->json('data.completed.total'))->toBe(0);
    expect(panel($this->disp, 'from=2026-12-17&to=2026-12-18')->json('data.completed.total'))->toBe(1);
    $monthSoFar = panel($this->disp)->json('data');
    expect($monthSoFar['period']['to'])->toBe('2026-12-18')->and($monthSoFar['completed']['total'])->toBe(1);

    $tomorrow = $now->addDay();
    Carbon::setTestNow($tomorrow);
    CarbonImmutable::setTestNow($tomorrow);
    expect(panel($this->disp)->json('data.period.to'))->toBe('2026-12-19');
});

test('every change of an order retires the answer: creation, edition, assignment, scheduling, start, completion, reassignment, rescheduling, reopening, cancellation', function (): void {
    $changes = [];
    $total = fn (): array => [panel($this->disp)->json('data.open.total'), panel($this->disp)->json('data.in_progress.total'), panel($this->disp)->json('data.overdue.total'), panel($this->disp)->json('data.completed.total')];
    $act = fn (string $action, array $body = []) => Flow::do($this->a, $id, $action, $body);

    expect($total())->toBe([0, 0, 0, 0]);

    // creation, by the API
    $id = $this->disp->post('/api/v1/work-orders', Orders::body($this->fx), ['Idempotency-Key' => (string) Str::uuid()])->assertCreated()->json('data.id');
    $changes['creation'] = $total();
    // edition: a deadline in the future first, to see "without a deadline" vanish from the panel and the priority is edited
    $this->disp->patch("/api/v1/work-orders/$id", ['priority' => 'urgent'])->assertOk();
    $changes['edition'] = panel($this->disp, 'priority=urgent')->json('data.open.total');
    // assignment, scheduling, start, completion
    $changes['assign'] = (function () use ($id) {
        Flow::do($this->a, $id, 'assign', ['technician_id' => $this->tech]);

        return panel($this->techUser)->json('data.open.total');
    })();
    $changes['schedule'] = (function () use ($id) {
        Flow::do($this->a, $id, 'schedule');

        return panel($this->disp)->json('data.open.by_status.scheduled');
    })();
    $changes['start'] = (function () use ($id) {
        Flow::do($this->a, $id, 'start');

        return $this->disp->get('/api/v1/dashboard')->json('data.in_progress.by_status.in_progress');
    })();
    $changes['complete'] = (function () use ($id) {
        Flow::do($this->a, $id, 'complete');

        return panel($this->disp)->json('data.completed.total');
    })();
    $changes['reopen'] = (function () use ($id) {
        Flow::do($this->a, $id, 'reopen');

        return panel($this->disp)->json('data.completed.total');
    })();
    $changes['pause'] = (function () use ($id) {
        Flow::do($this->a, $id, 'pause');

        return panel($this->disp)->json('data.in_progress.by_status.waiting');
    })();
    $changes['reassign'] = (function () use ($id) {
        Flow::reassign($this->a, $id, $this->other);

        return panel($this->disp, "technician_id={$this->other}")->json('data.in_progress.total');
    })();
    $changes['reschedule'] = (function () use ($id) {
        Flow::do($this->a, $id, 'reschedule_visit');

        return panel($this->disp)->json('data.open.by_status.scheduled');
    })();
    $changes['cancel'] = (function () use ($id) {
        Flow::do($this->a, $id, 'cancel');

        return panel($this->disp)->json('data.open.total');
    })();

    expect($changes)->toBe([
        'creation' => [1, 0, 0, 0], 'edition' => 1, 'assign' => 1, 'schedule' => 1, 'start' => 1, 'complete' => 1,
        'reopen' => 0, 'pause' => 1, 'reassign' => 1, 'reschedule' => 1, 'cancel' => 0,
    ]);
});

test('a change in company A does not retire the answer of company B (the generation is per company)', function (): void {
    $before = panel($this->dispB)->json('generated_at');
    $generations = fn () => [Redis::connection('cache')->get('serviceflow_test_cache_t:'.$this->a->id().':gen'), Redis::connection('cache')->get('serviceflow_test_cache_t:'.$this->b->id().':gen')];
    Orders::inStatus($this->a, $this->fx, 'open');

    expect(panel($this->dispB)->json('generated_at'))->toBe($before);
    expect(dashboardKeys())->toHaveCount(1)->and($generations())->not->toBeNull();
});

test('a change rolled back does not retire the answer: it is retired only when the transaction commits', function (): void {
    $first = panel($this->disp)->json('data');
    // ten seconds later: a panel that is computed again has another `generated_at`, so a retired answer cannot hide
    $later = CarbonImmutable::now()->addSeconds(10);
    Carbon::setTestNow($later);
    CarbonImmutable::setTestNow($later);

    try {
        $this->a->run(function () {
            DB::transaction(function (): void {
                Orders::inStatus($this->a, $this->fx, 'open');
                throw new RuntimeException('rolled back');
            });
        });
    } catch (RuntimeException) {
    }

    expect(panel($this->disp)->json('data'))->toBe($first);

    // and the same change, committed, is seen at once
    Orders::inStatus($this->a, $this->fx, 'open');
    $after = panel($this->disp)->json('data');
    expect($after['open']['total'])->toBe(1)->and($after['generated_at'])->not->toBe($first['generated_at']);
});
