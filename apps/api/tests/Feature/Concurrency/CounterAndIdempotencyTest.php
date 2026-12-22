<?php

use App\Modules\Tenancy\Actions\NextCounterValue;
use App\Modules\Tenancy\Idempotency\IdempotentOutcome;
use App\Modules\Tenancy\TenantContext;
use App\Modules\WorkOrders\Actions\CreateWorkOrder;
use App\Support\Http\ProblemException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Cleanup;
use Tests\Support\Orders;
use Tests\Support\ParallelWorkers;
use Tests\Support\Tenant;
use Tests\Support\Tenants;

// Concurrency on the REAL table `work_orders`: real connections, real processes, no per-test transaction. What runs in
// each process is the production action `CreateWorkOrder`: the idempotency key (RunIdempotently), the numbering (NextCounterValue), the
// references of the order and the insert into `work_orders`. Nothing here is a stand-in; a test that needs to hold the lock for a while or to fail after the
// key listens to the queries of the child process (tests/Support/concurrency-worker.php) and changes nothing in the application.

beforeEach(function (): void {
    Cleanup::all();
    $this->a = Tenants::create('Empresa A');
    $this->b = Tenants::create('Empresa B');
    $this->fxA = Orders::fixtures($this->a);
    $this->fxB = Orders::fixtures($this->b);
    $this->year = (int) now('America/Sao_Paulo')->format('Y');
});

afterEach(fn () => Cleanup::all());

/** @return array<string, mixed> one creation for a child process */
function g06Creation(object $test, Tenant $tenant, ?string $key = null, string $description = 'Problema relatado pelo cliente', array $options = []): array
{
    return [
        'company' => $tenant->id(),
        'user' => (string) $tenant->owner->getKey(),
        'key' => $key,
        'body' => Orders::body($tenant === $test->a ? $test->fxA : $test->fxB, ['description' => $description]),
        'options' => $options,
    ];
}

function g06Counter(Tenant $tenant): int
{
    return (int) app(TenantContext::class)->run($tenant->id(), fn () => DB::selectOne("select last_value from company_counters where name = 'work_order'")->last_value);
}

function g06Rows(string $sql, array $bindings = []): array
{
    // sf_maintenance bypasses RLS: counts what is really committed, whatever the tenant.
    return DB::connection('maintenance')->select($sql, $bindings);
}

/** One creation in this very process, by the production action, as the owner of the tenant (or as the given user). */
function g06Create(Tenant $tenant, array $fixtures, ?string $key, string $description = 'Problema relatado pelo cliente', ?object $user = null, array $extra = []): IdempotentOutcome
{
    $user ??= $tenant->owner;

    return app(TenantContext::class)->run($tenant->id(), fn () => app(CreateWorkOrder::class)->handle($user, Orders::body($fixtures, ['description' => $description, ...$extra]), (string) $key), (string) $user->getKey(), 'owner');
}

test('ISO-76: 100 parallel creations from 25 real processes give 1 to 50 per company, no gaps, on the real table', function (): void {
    $processes = array_fill(0, 25, [
        g06Creation($this, $this->a, (string) Str::uuid(), options: ['hold_ms' => 15]), g06Creation($this, $this->b, (string) Str::uuid(), options: ['hold_ms' => 15]),
        g06Creation($this, $this->a, (string) Str::uuid(), options: ['hold_ms' => 15]), g06Creation($this, $this->b, (string) Str::uuid(), options: ['hold_ms' => 15]),
    ]);
    // each creation has its own key: a key repeated by accident would be a replay, not a creation
    foreach ($processes as $i => $tasks) {
        foreach ($tasks as $j => $task) {
            $processes[$i][$j]['key'] = "race-$i-$j";
        }
    }

    $started = microtime(true);
    $results = ParallelWorkers::run($processes);
    $elapsed = microtime(true) - $started;

    expect($results)->toHaveCount(100)
        ->and(array_filter($results, fn (array $r): bool => ! $r['ok']))->toBeEmpty()
        ->and(array_filter($results, fn (array $r): bool => $r['status'] !== 201 || $r['replayed']))->toBeEmpty();

    foreach ([$this->a, $this->b] as $tenant) {
        $seqs = array_map(fn (array $r): int => (int) preg_replace('/^OS-\d{4}-0*/', '', $r['body']['data']['number']), array_filter($results, fn (array $r): bool => $r['company'] === $tenant->id()));
        sort($seqs);

        expect($seqs)->toBe(range(1, 50));
    }

    $rows = g06Rows('select company_id, count(*) c, min(number_seq) mn, max(number_seq) mx, count(distinct number) dn from work_orders group by company_id');
    expect($rows)->toHaveCount(2);
    foreach ($rows as $row) {
        expect([(int) $row->c, (int) $row->mn, (int) $row->mx, (int) $row->dn])->toBe([50, 1, 50, 50]);
    }
    expect([g06Counter($this->a), g06Counter($this->b)])->toBe([50, 50])
        // every order has its creation event, in the transaction of the order: 100 orders, 100 events, none without its order
        ->and((int) g06Rows("select count(*) c from audit_logs where event_type = 'work_order.created'")[0]->c)->toBe(100)
        ->and((int) g06Rows("select count(*) c from idempotency_keys where resource_type = 'work_order'")[0]->c)->toBe(100);

    $backends = array_unique(array_column($results, 'backend_pid'));
    $waited = array_filter(array_column($results, 'wait_ms'), fn (int $ms): bool => $ms >= 10);

    // Evidence for (the log folder is not versioned).
    file_put_contents(storage_path('logs/race-iso76.txt'), json_encode([
        'table' => 'work_orders',
        'creations' => count($results),
        'processes' => 25,
        'distinct_backend_pids' => count($backends),
        'creations_that_waited_on_the_counter_lock_ms_ge_10' => count($waited),
        'max_counter_wait_ms' => max(array_column($results, 'wait_ms')),
        'elapsed_s' => round($elapsed, 2),
    ], JSON_PRETTY_PRINT));

    expect(count($backends))->toBeGreaterThanOrEqual(20)
        ->and(count($waited))->toBeGreaterThan(0);
})->group('concurrency');

test('control: the rejected MAX()+1 numbering does break under the same parallel load, on the same table', function (): void {
    $task = g06Creation($this, $this->a, options: ['hold_ms' => 50, 'naive' => true]);
    $results = ParallelWorkers::run(array_fill(0, 25, [$task]));

    $failures = array_filter($results, fn (array $r): bool => ! $r['ok']);

    // Every process reads the same maximum before any commit: the UNIQUE constraint rejects the losers.
    expect($failures)->not->toBeEmpty()
        ->and(implode(' ', array_column($failures, 'error')))->toContain('Unique violation');
})->group('concurrency');

test('the same Idempotency-Key sent at once by 10 processes creates one order and 9 replays', function (): void {
    $task = g06Creation($this, $this->a, key: 'key-concurrent-1', description: 'same body of the request', options: ['hold_ms' => 300]);
    $results = ParallelWorkers::run(array_fill(0, 10, [$task]));

    expect(array_filter($results, fn (array $r): bool => ! $r['ok']))->toBeEmpty();

    $created = array_filter($results, fn (array $r): bool => ! $r['replayed']);
    $replayed = array_filter($results, fn (array $r): bool => $r['replayed']);

    expect($created)->toHaveCount(1)
        ->and($replayed)->toHaveCount(9);

    $original = array_values($created)[0]['body'];
    foreach ($replayed as $replay) {
        expect($replay['status'])->toBe(201)->and($replay['body'])->toEqual($original);
    }

    expect((int) g06Rows('select count(*) c from work_orders')[0]->c)->toBe(1)
        ->and(g06Counter($this->a))->toBe(1)
        ->and((int) g06Rows('select count(*) c from idempotency_keys')[0]->c)->toBe(1)
        ->and((int) g06Rows("select count(*) c from audit_logs where event_type = 'work_order.created'")[0]->c)->toBe(1);
})->group('concurrency');

test('same key and same payload replays the original order; same key with another payload is rejected (ISO-78)', function (): void {
    $first = g06Create($this->a, $this->fxA, 'k1', 'payload one has ten characters');
    $again = g06Create($this->a, $this->fxA, 'k1', 'payload one has ten characters');

    expect($first->replayed)->toBeFalse()
        ->and($again->replayed)->toBeTrue()
        ->and($again->body)->toEqual($first->body);

    expect(fn () => g06Create($this->a, $this->fxA, 'k1', 'payload two has ten characters'))
        ->toThrow(fn (ProblemException $e) => expect($e->problemCode)->toBe('idempotency_key_reuse'));

    expect((int) g06Rows('select count(*) c from work_orders')[0]->c)->toBe(1);
})->group('concurrency');

test('ISO-77: the same key used in two companies, or by two users of one company, makes distinct orders', function (): void {
    $colleague = $this->a->addMember('dispatcher');

    $inA = g06Create($this->a, $this->fxA, 'shared-key');
    $inB = g06Create($this->b, $this->fxB, 'shared-key');
    $byColleague = g06Create($this->a, $this->fxA, 'shared-key', user: $colleague);

    expect([$inA->replayed, $inB->replayed, $byColleague->replayed])->toBe([false, false, false])
        ->and(array_unique([$inA->body['data']['id'], $inB->body['data']['id'], $byColleague->body['data']['id']]))->toHaveCount(3)
        ->and([$inA->body['data']['number'], $inB->body['data']['number'], $byColleague->body['data']['number']])->toBe([
            "OS-$this->year-000001", "OS-$this->year-000001", "OS-$this->year-000002",
        ]);
})->group('concurrency');

test('a failure after the key was inserted rolls back key, order, event and counter; the retry recreates without a gap', function (): void {
    $results = ParallelWorkers::run([[g06Creation($this, $this->a, 'k-fail', options: ['fail_after_key' => true])]]);

    expect($results[0]['ok'])->toBeFalse()->and($results[0]['error'])->toContain('failure after the idempotency key was inserted');
    expect((int) g06Rows('select count(*) c from idempotency_keys')[0]->c)->toBe(0)
        ->and((int) g06Rows('select count(*) c from work_orders')[0]->c)->toBe(0)
        ->and((int) g06Rows("select count(*) c from audit_logs where event_type = 'work_order.created'")[0]->c)->toBe(0)
        ->and(g06Counter($this->a))->toBe(0);

    $retry = g06Create($this->a, $this->fxA, 'k-fail');

    expect($retry->replayed)->toBeFalse()
        ->and($retry->body['data']['number'])->toBe("OS-$this->year-000001");
})->group('concurrency');

test('a failure after the counter (a reference refused at the end of the creation) gives the number back', function (): void {
    $tenant = app(TenantContext::class);

    $thrown = false;
    try {
        $tenant->run($this->a->id(), fn () => DB::transaction(function (): void {
            app(NextCounterValue::class)();
            throw new RuntimeException('creation failed after the counter');
        }));
    } catch (RuntimeException) {
        $thrown = true;
    }

    expect($thrown)->toBeTrue()
        ->and(g06Create($this->a, $this->fxA, 'after-counter')->body['data']['number'])->toBe("OS-$this->year-000001");
})->group('concurrency');

test('an expired key that was not deleted is replaced, not replayed and not a conflict', function (): void {
    $old = g06Create($this->a, $this->fxA, 'k-old', 'payload one has ten characters');
    // The key outlives its 24 hours without the hourly job having removed it yet.
    app(TenantContext::class)->run($this->a->id(), fn () => DB::update("update idempotency_keys set expires_at = now() - interval '1 minute' where key = 'k-old'"));

    expect((int) g06Rows('select count(*) c from idempotency_keys where expires_at <= now()')[0]->c)->toBe(1);

    // Same payload: still a new order. Different payload: no 422 either, the old key counts as absent.
    $same = g06Create($this->a, $this->fxA, 'k-old', 'payload one has ten characters');
    expect($same->replayed)->toBeFalse()
        ->and($same->body['data']['id'])->not->toBe($old->body['data']['id'])
        ->and($same->body['data']['number'])->toBe("OS-$this->year-000002");

    $row = g06Rows('select resource_id, expires_at > now() as valid from idempotency_keys where key = ?', ['k-old']);
    expect($row)->toHaveCount(1)
        ->and($row[0]->resource_id)->toBe($same->body['data']['id'])
        ->and($row[0]->valid)->toBeTrue();
})->group('concurrency');

test('number_seq 100000, 999999, 1000000 and 1000001 give distinct numbers without violating UNIQUE, on the real generated column', function (): void {
    $numbers = [];

    foreach ([99999 => 100000, 999998 => 999999, 999999 => 1000000, 1000000 => 1000001] as $from => $expected) {
        app(TenantContext::class)->run($this->a->id(), fn () => DB::update("update company_counters set last_value = ? where name = 'work_order'", [$from]));

        $order = g06Create($this->a, $this->fxA, 'k-'.$expected)->body['data'];
        $numbers[$expected] = $order['number'];
        expect(g06Rows('select number_seq from work_orders where id = ?', [$order['id']])[0]->number_seq)->toBe($expected);
    }

    expect($numbers)->toBe([
        100000 => "OS-$this->year-100000",
        999999 => "OS-$this->year-999999",
        1000000 => "OS-$this->year-1000000",
        1000001 => "OS-$this->year-1000001",
    ]);
    // the contract of the number accepts a suffix of 6 digits or more
    foreach ($numbers as $number) {
        expect($number)->toMatch('/^OS-\d{4}-\d{6,}$/');
    }

    // Why the CASE matters: lpad alone truncates and would collide with number_seq 100000.
    expect(DB::selectOne("select lpad('1000000', 6, '0') as n")->n)->toBe('100000');
    // Why sorting by the string is wrong: the text order puts 1000000 before 999999.
    expect($numbers[1000000] < $numbers[999999])->toBeTrue();
})->group('concurrency');

test('the counter is given back on rollback (no gap) and companies count independently', function (): void {
    $tenant = app(TenantContext::class);

    $thrown = false;
    try {
        $tenant->run($this->a->id(), fn () => DB::transaction(function (): void {
            app(NextCounterValue::class)();
            throw new RuntimeException('creation failed after the counter');
        }));
    } catch (RuntimeException) {
        $thrown = true;
    }

    expect($thrown)->toBeTrue()
        ->and($tenant->run($this->a->id(), fn () => app(NextCounterValue::class)()))->toBe(1)
        ->and($tenant->run($this->b->id(), fn () => app(NextCounterValue::class)()))->toBe(1)
        ->and($tenant->run($this->a->id(), fn () => app(NextCounterValue::class)()))->toBe(2);
})->group('concurrency');

test('the counter creates its row on first use when the seed is missing (ON CONFLICT covers absence)', function (): void {
    $tenant = app(TenantContext::class);
    // sf_app cannot delete counters: the owner removes the seed (TRUNCATE is not subject to RLS).
    DB::connection('pgsql_owner')->unprepared('TRUNCATE company_counters');

    expect($tenant->run($this->a->id(), fn () => app(NextCounterValue::class)()))->toBe(1);
})->group('concurrency');

test('the process starts clean: no tenant survives in the database session', function (): void {
    expect(Str::length((string) DB::selectOne("select current_setting('app.company_id', true) as c")->c))->toBe(0);
})->group('concurrency');
