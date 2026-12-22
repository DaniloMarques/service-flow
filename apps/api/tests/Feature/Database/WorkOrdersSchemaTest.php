<?php

use App\Modules\WorkOrders\Support\Workflow;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Cleanup;
use Tests\Support\Orders;
use Tests\Support\Sql;
use Tests\Support\Tenants;

// data-model.md 5.1, 5.6, 6.2, 6.4, 7.17 to 7.19 (BR-WO-03, BR-WO-21, BR-WO-30, BR-WO-31, BR-CUS-13, BR-TEN-05): what the DATABASE refuses by itself, whatever the
// application does, for the three tables of the orders. The writes here go through the roles that exist (sf_app inside a tenant, sf_owner
// for what sf_app has no privilege for); the committed rows are cleaned by `Cleanup`.

beforeEach(function (): void {
    Cleanup::all();
    $this->a = Tenants::create('Empresa A');
    $this->b = Tenants::create('Empresa B');
    $this->fx = Orders::fixtures($this->a);
    $this->fxB = Orders::fixtures($this->b);
    $this->tech = Orders::technician($this->a);
    $this->techB = Orders::technician($this->b);
    $this->order = Orders::inStatus($this->a, $this->fx, 'assigned', $this->tech);
});

afterEach(fn () => Cleanup::all());

/** Thrown inside the transaction of `attempt` so that whatever the statement did is rolled back. */
final class RollbackAfterAttempt extends Exception {}

/** The SQLSTATE of what a connection answers to the statement inside the tenant (null when it worked); the transaction is rolled back either way. */
function attempt(string $connection, string $tenantId, callable $statement): ?string
{
    try {
        DB::connection($connection)->transaction(function () use ($connection, $tenantId, $statement): void {
            Sql::tenant($connection, $tenantId);
            $statement(DB::connection($connection));
            throw new RollbackAfterAttempt;
        });
    } catch (RollbackAfterAttempt) {
        return null;
    } catch (QueryException $e) {
        return (string) $e->getCode();
    }

    return null;
}

/** What the placeholders of the data sets stand for (they are made in `beforeEach`, after the data sets are read). */
function real(object $test, mixed $value): mixed
{
    return match ($value) {
        '__tech__' => $test->tech,
        '__owner__' => (string) $test->a->owner->getKey(),
        '__other__' => (string) $test->b->owner->getKey(),
        '__b__' => $test->b->id(),
        default => $value,
    };
}

/** The SQLSTATE of a statement that sf_app runs inside the tenant of A (or of the given one). */
function asApp(object $test, string $sql, array $bindings = [], string $tenant = 'a'): ?string
{
    return attempt('pgsql', $test->{$tenant}->id(), fn ($connection) => $connection->statement($sql, $bindings));
}

/** The same as sf_owner, which owns the tables (and so holds every privilege on them). */
function asOwner(object $test, string $sql, array $bindings = []): ?string
{
    return attempt('pgsql_owner', $test->a->id(), fn ($connection) => $connection->statement($sql, $bindings));
}

/** A complete insert of an order with the given columns changed, so each test names only what it breaks. */
function insertOrder(object $test, array $override = []): array
{
    $now = now()->toDateTimeString();
    $row = [
        'id' => (string) Str::uuid7(), 'company_id' => $test->a->id(), 'number_seq' => random_int(100, 900000), 'number_year' => 2026,
        'customer_id' => $test->fx['customer'], 'address_id' => $test->fx['address'], 'contact_id' => $test->fx['contact'], 'asset_id' => $test->fx['asset'], 'service_id' => $test->fx['service'],
        'status' => 'open', 'priority' => 'normal', 'description' => 'Uma ordem de teste do banco.', 'estimated_duration_minutes' => 60,
        'created_by' => (string) $test->a->owner->getKey(), 'created_at' => $now, 'updated_at' => $now,
        ...array_map(fn ($value) => real($test, $value), $override),
    ];

    return [
        'insert into work_orders ('.implode(', ', array_keys($row)).') values ('.implode(', ', array_fill(0, count($row), '?')).')',
        array_values($row),
    ];
}

test('the three tables have forced row level security with the tenant policy, and the application role has no DELETE on any of them', function (): void {
    $owner = DB::connection('pgsql_owner');

    foreach (['work_orders', 'work_order_assignments', 'work_order_status_history'] as $table) {
        $row = $owner->selectOne('select relrowsecurity, relforcerowsecurity from pg_class where oid = ?::regclass', [$table]);
        expect($row->relrowsecurity)->toBeTrue("$table has RLS")->and($row->relforcerowsecurity)->toBeTrue("$table forces it")
            ->and($owner->selectOne("select count(*) c from pg_policies where tablename = ? and policyname = 'tenant_isolation'", [$table])->c)->toBe(1)
            ->and($owner->selectOne("select has_table_privilege('sf_app', ?, 'DELETE') as p", [$table])->p)->toBeFalse("sf_app deletes from $table")
            ->and($owner->selectOne("select has_table_privilege('sf_app', ?, 'TRUNCATE') as p", [$table])->p)->toBeFalse();
    }
    // the history is written once; the assignment is closed, never rewritten by privilege alone
    expect($owner->selectOne("select has_table_privilege('sf_app', 'work_order_status_history', 'UPDATE') as p")->p)->toBeFalse()
        ->and($owner->selectOne("select has_table_privilege('sf_app', 'work_order_status_history', 'INSERT') as p")->p)->toBeTrue()
        ->and($owner->selectOne("select has_table_privilege('sf_app', 'work_orders', 'UPDATE') as p")->p)->toBeTrue();
});

test('RLS: a company sees none of the rows of another, cannot write one for it, and a session with no tenant sees nothing', function (): void {
    Orders::inStatus($this->b, $this->fxB, 'open');
    $count = fn (string $sql = 'select count(*) c from work_orders') => DB::selectOne($sql)->c;

    Sql::tenant('pgsql', $this->a->id());
    expect($count())->toBe(1);
    Sql::tenant('pgsql', $this->b->id());
    expect($count())->toBe(1);
    Sql::tenant('pgsql', null);
    expect($count())->toBe(0);

    [$sql, $bindings] = insertOrder($this, ['company_id' => $this->b->id()]);
    expect(asApp($this, $sql, $bindings))->toBe('42501');
});

test('BR-TEN-05: the composite foreign keys refuse a contact, an address or a piece of equipment of ANOTHER customer of the same company, and anything of another company', function (string $column, array $replacement): void {
    $other = Orders::fixtures($this->a, ' Outro');
    $fxB = $this->fxB;
    [$sql, $bindings] = insertOrder($this, match ($replacement[0]) {
        'other customer' => [$column => $other[$replacement[1]]],
        'other company' => [$column => $fxB[$replacement[1]]],
    });

    expect(asApp($this, $sql, $bindings))->toBe('23503');
})->with([
    ['contact_id', ['other customer', 'contact']], ['address_id', ['other customer', 'address']], ['asset_id', ['other customer', 'asset']],
    ['customer_id', ['other company', 'customer']], ['service_id', ['other company', 'service']], ['address_id', ['other company', 'address']],
]);

test('the technician and the authors have to be of the company too (23503), and a valid row is accepted', function (): void {
    [$sql, $bindings] = insertOrder($this, ['status' => 'assigned', 'technician_id' => $this->techB]);
    expect(asApp($this, $sql, $bindings))->toBe('23503');

    [$sql, $bindings] = insertOrder($this, ['created_by' => (string) $this->b->owner->getKey()]);
    expect(asApp($this, $sql, $bindings))->toBe('23503');

    [$sql, $bindings] = insertOrder($this, ['status' => 'assigned', 'technician_id' => $this->tech]);
    expect(asApp($this, $sql, $bindings))->toBeNull();
});

test('data-model.md 7.17: the CHECKs refuse the states and values that cannot exist', function (string $label, array $override): void {
    [$sql, $bindings] = insertOrder($this, $override);

    expect(asApp($this, $sql, $bindings))->toBe('23514', $label);
})->with([
    'a status that is not one' => ['status', ['status' => 'paused']],
    'a priority that is not one' => ['priority', ['priority' => 'critical']],
    'a source that is not one' => ['source', ['source' => 'phone']],
    'a description of 9 characters' => ['description', ['description' => 'nove nove']],
    'a duration of 4 minutes' => ['duration', ['estimated_duration_minutes' => 4]],
    'a duration of 1441 minutes' => ['duration 2', ['estimated_duration_minutes' => 1441]],
    'a deadline before the creation' => ['due_at', ['due_at' => '2000-01-01 00:00:00']],
    'waiting without a reason' => ['waiting', ['status' => 'waiting', 'technician_id' => '__tech__']],
    'completed without a result' => ['completed', ['status' => 'completed', 'technician_id' => '__tech__']],
    'scheduled without a date' => ['scheduled', ['status' => 'scheduled', 'technician_id' => '__tech__']],
    'assigned without a technician' => ['assigned', ['status' => 'assigned']],
    'in progress without a technician' => ['in_progress', ['status' => 'in_progress']],
    'open with a technician' => ['open', ['status' => 'open', 'technician_id' => '__tech__']],
    'closed without the closing date' => ['closed_at', ['status' => 'closed', 'technician_id' => '__tech__', 'outcome' => 'resolved', 'result_summary' => 'Resultado do serviço feito.']],
    'a closing date without the status' => ['closed_at 2', ['closed_at' => '2026-12-22 10:00:00']],
    'a cancellation date without the status' => ['cancelled_at', ['cancelled_at' => '2026-12-22 10:00:00', 'cancelled_by' => '__owner__']],
    'an outcome that is not one' => ['outcome', ['outcome' => 'maybe']],
    'a waiting reason that is not one' => ['waiting_reason', ['waiting_reason' => 'because']],
]);

test('the placeholders of the table above are real: with the technician, the reason and the result filled in, the same states are accepted', function (): void {
    $owner = (string) $this->a->owner->getKey();
    foreach ([
        ['status' => 'waiting', 'technician_id' => $this->tech, 'waiting_reason' => 'awaiting_parts'],
        ['status' => 'completed', 'technician_id' => $this->tech, 'outcome' => 'resolved', 'result_summary' => 'Resultado do serviço feito.'],
        ['status' => 'scheduled', 'technician_id' => $this->tech, 'scheduled_at' => '2026-12-30 10:00:00'],
        ['status' => 'closed', 'technician_id' => $this->tech, 'outcome' => 'resolved', 'result_summary' => 'Resultado do serviço feito.', 'closed_at' => '2026-12-22 10:00:00', 'closed_by' => $owner],
        // cancelled keeps the technician it had and has none when it was cancelled open
        ['status' => 'cancelled', 'technician_id' => $this->tech, 'cancelled_at' => '2026-12-22 10:00:00', 'cancelled_by' => $owner],
        ['status' => 'cancelled', 'cancelled_at' => '2026-12-22 10:00:00', 'cancelled_by' => $owner],
    ] as $override) {
        [$sql, $bindings] = insertOrder($this, $override);
        expect(asApp($this, $sql, $bindings))->toBeNull(json_encode($override));
    }
});

test('BR-WO-30 and 5.1: number, year, source, authorship, company and creation instant never change; the number is generated and cannot be written', function (string $column, mixed $value): void {
    expect(asApp($this, "update work_orders set $column = ? where id = ?", [real($this, $value), $this->order]))->toBe('23001');
})->with([
    ['number_seq', 999], ['number_year', 2030], ['source', 'portal'], ['created_by', '__other__'], ['company_id', '__b__'], ['created_at', '2020-01-01 00:00:00'],
]);

test('the generated columns cannot be written, and the number is built from the year and the sequence (6 digits, growing past 999999)', function (): void {
    expect(asApp($this, "update work_orders set number = 'OS-2026-000999' where id = ?", [$this->order]))->toBe('428C9')
        ->and(asApp($this, 'update work_orders set priority_weight = 1 where id = ?', [$this->order]))->toBe('428C9');

    Sql::tenant('pgsql', $this->a->id());
    $row = DB::selectOne('select number, number_seq, priority_weight from work_orders where id = ?', [$this->order]);
    expect($row->number)->toBe(sprintf('OS-%d-%06d', now()->year, $row->number_seq))->and($row->priority_weight)->toBe(2);
    // the unique indexes of the numbering
    expect(DB::connection('pgsql_owner')->selectOne("select count(*) c from pg_indexes where tablename = 'work_orders' and indexdef like '%UNIQUE%(company_id, number_seq)%'")->c)->toBe(1)
        ->and(DB::connection('pgsql_owner')->selectOne("select count(*) c from pg_constraint where conrelid = 'work_orders'::regclass and contype = 'u' and conname = 'work_orders_company_number_unique'")->c)->toBe(1);
});

test('BR-WO-31: a closed or a cancelled order cannot be updated, by any application role; an open one can', function (): void {
    $closed = Orders::inStatus($this->a, $this->fx, 'closed', $this->tech);
    $cancelled = Orders::inStatus($this->a, $this->fx, 'cancelled');
    $open = Orders::inStatus($this->a, $this->fx, 'open');

    expect(asApp($this, "update work_orders set description = 'Mudança que o banco deve recusar.' where id = ?", [$closed]))->toBe('23001')
        ->and(asApp($this, "update work_orders set description = 'Mudança que o banco deve recusar.' where id = ?", [$cancelled]))->toBe('23001')
        ->and(asApp($this, "update work_orders set priority = 'high' where id = ?", [$closed]))->toBe('23001')
        ->and(asApp($this, "update work_orders set priority = 'high' where id = ?", [$open]))->toBeNull();
});

test('the history carries the 18 transitions of data-model.md 6.2 as a CHECK: each is accepted, and every other pair of the 64 is refused with every code', function (): void {
    // the matrix of the code (`Workflow`), which WorkflowMatrixTest compares to the documents and to the constraint itself
    $transitions = array_map(fn (array $t): array => [$t['from'], $t['to']], Workflow::TRANSITIONS);
    $statuses = ['open', 'assigned', 'scheduled', 'in_progress', 'waiting', 'completed', 'closed', 'cancelled'];
    $insert = fn (string $code, string $from, string $to): ?string => asApp($this,
        'insert into work_order_status_history (company_id, work_order_id, transition_code, from_status, to_status, actor_user_id, occurred_at) values (?, ?, ?, ?, ?, ?, now())',
        [$this->a->id(), $this->order, $code, $from, $to, (string) $this->a->owner->getKey()]);

    $accepted = 0;
    $refused = 0;
    foreach ($transitions as $code => [$from, $to]) {
        expect($insert($code, $from, $to))->toBeNull("$code $from to $to");
        $accepted++;
    }
    foreach ($statuses as $from) {
        foreach ($statuses as $to) {
            $code = array_search([$from, $to], $transitions, true);
            foreach (array_keys($transitions) as $anyCode) {
                if ($anyCode === $code) {
                    continue;
                }
                expect($insert($anyCode, $from, $to))->toBe('23514', "$anyCode with $from to $to");
                $refused++;
            }
        }
    }
    // T19 and a code that does not exist
    expect($insert('T19', 'open', 'scheduled'))->toBe('23514')->and($insert('T00', 'open', 'open'))->toBe('23514');
    expect([$accepted, $refused])->toBe([18, 64 * 18 - 18]);
});

test('BR-WO-21 and 6.4: the history is append-only for every role (the owner too), and an assignment can only be closed', function (): void {
    $owner = (string) $this->a->owner->getKey();
    $history = (string) Str::uuid7();
    $assignment = DB::connection('pgsql_owner')->transaction(function () use ($history, $owner): string {
        Sql::tenant('pgsql_owner', $this->a->id());
        DB::connection('pgsql_owner')->insert("insert into work_order_status_history (id, company_id, work_order_id, transition_code, from_status, to_status, actor_user_id, occurred_at) values (?, ?, ?, 'T01', 'open', 'assigned', ?, now())", [$history, $this->a->id(), $this->order, $owner]);

        return (string) DB::connection('pgsql_owner')->selectOne('select id from work_order_assignments where work_order_id = ?', [$this->order])->id;
    });
    $asOwner = fn (string $sql, array $bindings) => asOwner($this, $sql, $bindings);

    // the history: the owner, who has the privilege, is stopped by the trigger; sf_app by the privilege
    expect($asOwner("update work_order_status_history set reason = 'x' where id = ?", [$history]))->toBe('23001')
        ->and($asOwner('delete from work_order_status_history where id = ?', [$history]))->toBe('23001')
        ->and(asApp($this, "update work_order_status_history set reason = 'x' where id = ?", [$history]))->toBe('42501')
        ->and(asApp($this, 'delete from work_order_status_history where id = ?', [$history]))->toBe('42501');

    // the assignment: closing it is the only change; who, which order, which technician and when never change; it is never deleted
    $close = "update work_order_assignments set unassigned_at = now() + interval '1 minute', unassigned_by = '$owner', end_reason = 'Troca' where id = ?";
    expect(asApp($this, $close, [$assignment]))->toBeNull()
        ->and(asApp($this, "update work_order_assignments set technician_id = '{$this->techB}' where id = ?", [$assignment]))->toBe('23001')
        ->and(asApp($this, "update work_order_assignments set assigned_at = now() + interval '1 day' where id = ?", [$assignment]))->toBe('23001')
        ->and(asApp($this, "update work_order_assignments set work_order_id = '$history' where id = ?", [$assignment]))->toBe('23001')
        ->and(asApp($this, 'delete from work_order_assignments where id = ?', [$assignment]))->toBe('42501')
        ->and($asOwner('delete from work_order_assignments where id = ?', [$assignment]))->toBe('23001')
        // closed by a user but with no instant, or the instant before the start: refused
        ->and(asApp($this, "update work_order_assignments set unassigned_by = '$owner' where id = ?", [$assignment]))->toBe('23514')
        ->and(asApp($this, "update work_order_assignments set unassigned_at = assigned_at - interval '1 second', unassigned_by = '$owner' where id = ?", [$assignment]))->toBe('23514');
});

test('BR-WO-21: an order has at most ONE current assignment (23505), and any number of closed ones', function (): void {
    $owner = (string) $this->a->owner->getKey();
    $insert = 'insert into work_order_assignments (company_id, work_order_id, technician_id, assigned_at, assigned_by, unassigned_at, unassigned_by) values (?, ?, ?, now(), ?, %s)';

    // the fixture already has the current one of `$this->order`: a second current one is refused
    expect(asApp($this, sprintf($insert, 'null, null'), [$this->a->id(), $this->order, $this->tech, $owner]))->toBe('23505')
        ->and(asApp($this, sprintf($insert, "now() + interval '1 minute', ?"), [$this->a->id(), $this->order, $this->tech, $owner, $owner]))->toBeNull();
});

test('BR-CUS-13: a customer, contact, address, equipment, service or technician that an order points at cannot be deleted from the database (23503), even by the owner of the tables', function (string $table, string $key): void {
    $id = $key === 'technician' ? $this->tech : $this->fx[$key];
    expect(asOwner($this, "delete from $table where id = ?", [$id]))->toBe('23503');
    // and sf_app has no DELETE at all on them (BR-CUS-13)
    expect(asApp($this, "delete from $table where id = ?", [$id]))->toBe('42501');
})->with([['customers', 'customer'], ['customer_contacts', 'contact'], ['customer_addresses', 'address'], ['customer_assets', 'asset'], ['services', 'service'], ['technicians', 'technician']]);

test('the indexes of data-model.md 7.17 exist, the partial ones with their predicates', function (): void {
    $indexes = collect(DB::connection('pgsql_owner')->select("select indexname, indexdef from pg_indexes where tablename = 'work_orders'"))->pluck('indexdef', 'indexname');

    expect($indexes->keys()->all())->toContain('work_orders_by_status', 'work_orders_by_technician', 'work_orders_by_customer', 'work_orders_by_priority', 'work_orders_open_by_due_at',
        'work_orders_open_without_due_at', 'work_orders_by_scheduled_at', 'work_orders_by_completed_at', 'work_orders_company_number_unique');
    expect($indexes['work_orders_by_status'])->toContain('(company_id, status, number_seq DESC)')
        ->and($indexes['work_orders_by_technician'])->toContain('(company_id, technician_id, status, scheduled_at)')->toContain('WHERE (technician_id IS NOT NULL)')
        ->and($indexes['work_orders_open_by_due_at'])->toContain('due_at IS NOT NULL')->toContain("'in_progress'")
        ->and($indexes['work_orders_open_without_due_at'])->toContain('due_at IS NULL')
        ->and($indexes['work_orders_by_priority'])->toContain('priority_weight DESC, number_seq DESC');
    $assignments = collect(DB::connection('pgsql_owner')->select("select indexname, indexdef from pg_indexes where tablename = 'work_order_assignments'"))->pluck('indexdef', 'indexname');
    expect($assignments['work_order_assignments_one_current'])->toContain('UNIQUE')->toContain('unassigned_at IS NULL')
        ->and($assignments['work_order_assignments_by_technician'])->toContain('assigned_at DESC');
});

/** The SQLSTATE of a change of the status of an order, inside a transaction that is made to check its deferred constraints at once, as the commit would. */
function moveStatus(object $test, string $order, string $to, array $extra = [], ?callable $history = null): ?string
{
    return attempt('pgsql', $test->a->id(), function ($connection) use ($order, $to, $extra, $history): void {
        $now = now()->format('Y-m-d H:i:s.uP');
        $sets = array_merge(['status' => $to, 'status_changed_at' => $now], $extra);
        $connection->update('update work_orders set '.implode(', ', array_map(fn (string $column): string => "$column = ?", array_keys($sets))).' where id = ?', [...array_values($sets), $order]);
        if ($history !== null) {
            $history($connection, $now);
        }
        $connection->statement('SET CONSTRAINTS ALL IMMEDIATE');
    });
}

test('5.7 and 6.2 (BR-AUD-01): a status that changes without its row in the history is refused by the database at commit; with the row of THAT change it is accepted', function (): void {
    $owner = (string) $this->a->owner->getKey();
    $row = fn (string $code, string $from, string $to, ?string $at = null) => fn ($connection, string $now) => $connection->insert(
        'insert into work_order_status_history (company_id, work_order_id, transition_code, from_status, to_status, actor_user_id, occurred_at) values (?, ?, ?, ?, ?, ?, ?)',
        [$this->a->id(), $this->order, $code, $from, $to, $owner, $at ?? $now],
    );
    $columns = ['first_started_at' => now()->format('Y-m-d H:i:s.uP')];

    // no row at all, the row of ANOTHER change, the right pair at another instant: refused
    expect(moveStatus($this, $this->order, 'in_progress', $columns))->toBe('23514')
        ->and(moveStatus($this, $this->order, 'in_progress', $columns, $row('T01', 'open', 'assigned')))->toBe('23514')
        ->and(moveStatus($this, $this->order, 'in_progress', $columns, $row('T05', 'assigned', 'in_progress', now()->subDay()->format('Y-m-d H:i:s.uP'))))->toBe('23514')
        // the row of the change (the order was `assigned`): accepted
        ->and(moveStatus($this, $this->order, 'in_progress', $columns, $row('T05', 'assigned', 'in_progress')))->toBeNull()
        // a change that is not one of the 18 has no row it could match, because the CHECK of the history refuses the row
        ->and(moveStatus($this, $this->order, 'completed', ['outcome' => 'resolved', 'result_summary' => 'Resultado do serviço feito.', 'completed_at' => now()->format('Y-m-d H:i:s.uP')], $row('T12', 'assigned', 'completed')))->toBe('23514');
    // an update that does not touch the status needs no row
    expect(asApp($this, "update work_orders set priority = 'high' where id = ?", [$this->order]))->toBeNull();
});

test('6.2: of the 64 pairs, a change of status of the order is accepted by the database only for the 18 of the matrix (each with the row of its code, in the same transaction)', function (): void {
    $statuses = ['open', 'assigned', 'scheduled', 'in_progress', 'waiting', 'completed', 'closed', 'cancelled'];
    $owner = (string) $this->a->owner->getKey();
    $columnsFor = fn (string $to): array => match ($to) {
        'open' => ['technician_id' => null, 'scheduled_at' => null],
        'assigned' => ['technician_id' => $this->tech],
        'scheduled' => ['scheduled_at' => now()->addDay()->format('Y-m-d H:i:s.uP')],
        'in_progress' => [],
        'waiting' => ['waiting_reason' => 'awaiting_parts'],
        'completed' => ['outcome' => 'resolved', 'result_summary' => 'Resultado do serviço feito.', 'completed_at' => now()->format('Y-m-d H:i:s.uP')],
        'closed' => ['outcome' => 'resolved', 'result_summary' => 'Resultado do serviço feito.', 'closed_at' => now()->format('Y-m-d H:i:s.uP'), 'closed_by' => $owner],
        'cancelled' => ['cancelled_at' => now()->format('Y-m-d H:i:s.uP'), 'cancelled_by' => $owner],
    };
    $accepted = [];

    foreach ($statuses as $from) {
        foreach ($statuses as $to) {
            $id = Orders::inStatus($this->a, $this->fx, $from, in_array($from, ['open', 'cancelled'], true) ? null : $this->tech);
            if (in_array($from, ['closed', 'cancelled'], true)) {
                // read only: the trigger of BR-WO-31 stops every change, the status included (a different SQLSTATE: 23001)
                expect(moveStatus($this, $id, $to, $columnsFor($to)))->not->toBeNull();

                continue;
            }
            // the pair is accepted if there is a code for it: the history row is what the application writes with the change
            $code = array_search([$from, $to], array_map(fn (array $t): array => [$t['from'], $t['to']], Workflow::TRANSITIONS), true);
            $extra = $columnsFor($to);
            if ($from === 'scheduled' && $to === 'in_progress') {
                $extra += ['first_started_at' => now()->format('Y-m-d H:i:s.uP')];
            }
            $state = moveStatus($this, $id, $to, $extra, fn ($connection, string $now) => $connection->insert(
                'insert into work_order_status_history (company_id, work_order_id, transition_code, from_status, to_status, actor_user_id, occurred_at) values (?, ?, ?, ?, ?, ?, ?)',
                [$this->a->id(), $id, $code === false ? 'T01' : $code, $from, $to, $owner, $now],
            ));
            if ($state === null) {
                $accepted[] = "$from>$to";
            }
        }
    }

    // the 18 pairs of the matrix, and no other (`in_progress` to `scheduled`, for instance, has no code to write)
    $expected = array_values(array_map(fn (array $t): string => "$t[from]>$t[to]", Workflow::TRANSITIONS));
    sort($accepted);
    sort($expected);
    expect($accepted)->toBe($expected);
});
