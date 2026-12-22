<?php

use App\Modules\WorkOrders\Actions\TransitionWorkOrder;
use App\Modules\WorkOrders\Models\WorkOrder;
use App\Modules\WorkOrders\Models\WorkOrderStatusHistory;
use App\Modules\WorkOrders\Support\Workflow;
use App\Modules\WorkOrders\Support\WorkOrderStatuses;
use App\Support\Http\ProblemException;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Yaml\Yaml;
use Tests\Support\Flow;
use Tests\Support\OpenApiContract;
use Tests\Support\Orders;
use Tests\Support\ResetValkey;
use Tests\Support\SignedIn;
use Tests\Support\Tenants;

// US-WO-22 (AC-WO-22-01 to 03), BR-WO-T00, BR-WO-T-FINAL, BR-WO-31: the matrix of the workflow is proved in THREE layers that must say the same
// thing: the documentation (business-rules.md 7.6.1 and 7.6.2, data-model.md 6.2, conventions.md 16.2, the contract), the application (the 12 actions
// against the 8 statuses, by HTTP, and the 64 pairs) and the database (the CHECK of the history, and the trigger that wants a history row for every
// change of status). `Workflow::TRANSITIONS` is the one place the code writes it.

uses(DatabaseTransactions::class);

beforeEach(function (): void {
    ResetValkey::sessionsAndLimits();
    $this->a = Tenants::create('Empresa A');
    $this->fx = Orders::fixtures($this->a);
    $this->tech = Orders::technician($this->a);
    $this->owner = SignedIn::as($this, $this->a, 'owner');
});

/** @return array<string, array{from: string, to: string}> code => pair, as the matrix of the code says it */
function matrixOfTheCode(): array
{
    return array_map(fn (array $t): array => ['from' => $t['from'], 'to' => $t['to']], Workflow::TRANSITIONS);
}

function docs(string $relative): string
{
    $path = dirname(base_path()).'/docs/'.$relative;
    expect(is_file($path))->toBeTrue("the document is not mounted at $path");

    return (string) file_get_contents($path);
}

function orderAt(object $test, string $status): string
{
    return Flow::order($test->a, $test->fx, $status, $test->tech);
}

// ---- layer 1: the documentation ----

test('documentation: the 18 transitions of business-rules.md 7.6.2 (code, origin, destination, action, permissions) are the matrix of the code', function (): void {
    $verbs = ['atribuir' => 'assign', 'cancelar' => 'cancel', 'agendar' => 'schedule', 'desatribuir' => 'unassign', 'iniciar' => 'start', 'desagendar' => 'unschedule',
        'pausar' => 'pause', 'concluir' => 'complete', 'retomar' => 'resume', 'reagendar nova visita' => 'reschedule_visit', 'fechar' => 'close', 'reabrir' => 'reopen'];
    $found = [];

    foreach (explode("\n", docs('product/business-rules.md')) as $line) {
        if (preg_match('/^\| BR-WO-T(\d\d) \| `(\w+)` → `(\w+)` \(([^;)]+)[;)][^|]*\| ([^|]+) \|/', $line, $m) !== 1) {
            continue;
        }
        preg_match_all('/`([a-z_.]+)`/', $m[5], $permissions);
        $verb = trim(preg_replace('/ para retrabalho$/', '', $m[4]));
        $found["T$m[1]"] = ['action' => $verbs[$verb] ?? "?$verb", 'from' => $m[2], 'to' => $m[3], 'permissions' => $permissions[1]];
    }

    expect($found)->toHaveCount(18)->and($found)->toEqual(Workflow::TRANSITIONS);
});

test('documentation: the grid origin x destination of business-rules.md 7.6.1 has exactly the 18 pairs of the matrix', function (): void {
    $text = explode('#### 7.6.2', explode('#### 7.6.1', docs('product/business-rules.md'), 2)[1], 2)[0];
    $header = null;
    $found = [];

    foreach (explode("\n", $text) as $line) {
        if (str_starts_with($line, '| Origem')) {
            $header = array_map('trim', explode('|', trim($line, '| ')));
        } elseif ($header !== null && preg_match('/^\| \*\*(\w+)\*\* \|/', $line, $m) === 1) {
            $cells = array_map('trim', explode('|', trim($line, '| ')));
            foreach ($cells as $i => $cell) {
                if ($i > 0 && preg_match('/^T\d\d$/', $cell) === 1) {
                    $found[$cell] = ['from' => $m[1], 'to' => $header[$i]];
                }
            }
        }
    }
    ksort($found);

    expect($found)->toHaveCount(18)->and($found)->toEqual(matrixOfTheCode());
});

test('documentation: data-model.md 6.2 and conventions.md 16.2 list the same pairs and actions', function (): void {
    $table = [];
    foreach (explode("\n", explode('### 6.3', explode('### 6.2', docs('architecture/data-model.md'), 2)[1], 2)[0]) as $line) {
        if (preg_match_all('/\| (T\d\d) \| `(\w+)` → `(\w+)` /', $line, $all, PREG_SET_ORDER) > 0) {
            foreach ($all as [, $code, $from, $to]) {
                $table[$code] = ['from' => $from, 'to' => $to];
            }
        }
    }
    ksort($table);
    expect($table)->toHaveCount(18)->and($table)->toEqual(matrixOfTheCode());

    // conventions.md 16.2: action => origins and codes
    $actions = [];
    foreach (explode("\n", explode('Os 64 pares', explode('### 16.2', docs('architecture/api/conventions.md'), 2)[1], 2)[0]) as $line) {
        if (preg_match('/^\| `(\w+)` \| (.+?) \| ([T0-9, ;]+) \|$/', $line, $m) === 1) {
            $actions[$m[1]] = array_values(array_filter(array_map('trim', preg_split('/[,;]/', $m[3]))));
        }
    }
    $fromCode = [];
    foreach (Workflow::TRANSITIONS as $code => $t) {
        $fromCode[$t['action']][] = $code;
    }
    expect($actions)->toHaveCount(12)->and($actions)->toEqual($fromCode);
});

test('documentation: the contract has the same twelve actions in the body of the transitions, and the same names of allowed_actions', function (): void {
    $document = Yaml::parseFile(OpenApiContract::path());
    $mapping = array_keys($document['components']['schemas']['TransitionRequest']['discriminator']['mapping']);
    $named = $document['components']['schemas']['WorkOrderActionName']['enum'];

    expect($mapping)->toEqualCanonicalizing(Workflow::actions())
        ->and($named)->toEqual(Workflow::ACTION_ORDER)
        ->and(array_diff(Workflow::actions(), $named))->toBe([])
        ->and($document['components']['schemas']['WorkOrderStatus']['enum'])->toEqual(WorkOrderStatuses::ALL);
});

// ---- layer 3: the database ----

test('database: the CHECK of the history is the matrix of the code and of the documents: the same 18 triples', function (): void {
    $definition = DB::connection('pgsql_owner')->selectOne("select pg_get_constraintdef(oid) as def from pg_constraint where conname = 'work_order_status_history_transition_check'")->def;
    preg_match_all("/'(T\d\d)'[^']*'([a-z_]+)'[^']*'([a-z_]+)'/", $definition, $all, PREG_SET_ORDER);
    $triples = [];
    foreach ($all as [, $code, $from, $to]) {
        $triples[$code] = ['from' => $from, 'to' => $to];
    }
    ksort($triples);

    expect($triples)->toHaveCount(18)->and($triples)->toEqual(matrixOfTheCode());
});

// ---- layer 2: the application ----

test('AC-WO-22-01 and 02 by HTTP: each of the 12 actions in each of the 8 statuses is the transition of the matrix (200, one history row) or a 409 that writes nothing', function (string $status, string $action): void {
    $id = orderAt($this, $status);
    $snapshot = fn (): array => $this->a->run(fn (): array => [WorkOrder::query()->whereKey($id)->first()->only(['status', 'technician_id', 'scheduled_at', 'result_summary']), WorkOrderStatusHistory::query()->where('work_order_id', $id)->count()]);
    $before = $snapshot();
    $code = Workflow::resolve($action, $status);

    $response = $this->owner->post("/api/v1/work-orders/$id/transitions", Flow::body($action, $status, $this->tech));

    if ($code !== null) {
        $response->assertOk()->assertJsonPath('data.status', Workflow::TRANSITIONS[$code]['to']);
        OpenApiContract::assertOperation($response, 'transitionWorkOrder', 200);
        $rows = $this->a->run(fn () => WorkOrderStatusHistory::query()->where('work_order_id', $id)->orderByDesc('occurred_at')->get());
        expect($rows)->toHaveCount($before[1] + 1)->and($rows[0]->transition_code)->toBe($code)->and($rows[0]->from_status)->toBe($status)->and($rows[0]->to_status)->toBe(Workflow::TRANSITIONS[$code]['to']);
    } else {
        $response->assertStatus(409)->assertJsonPath('code', WorkOrderStatuses::isLocked($status) ? 'work_order_locked' : 'invalid_status_transition')->assertJsonPath('current_status', $status);
        OpenApiContract::assertOperation($response, 'transitionWorkOrder', 409);
        expect($snapshot())->toEqual($before);
    }
})->with(function () {
    foreach (WorkOrderStatuses::ALL as $status) {
        foreach (Workflow::actions() as $action) {
            yield "$action in $status" => [$status, $action];
        }
    }
});

test('AC-WO-22-02 (BR-WO-T00): of the 64 pairs origin x destination exactly the 18 of the matrix can be made, by an action that leads there; the other 46 are refused and nothing is written', function (): void {
    $made = [];
    $refused = 0;
    $actionsTo = [];
    foreach (Workflow::TRANSITIONS as $t) {
        $actionsTo[$t['to']][$t['action']] = true;
    }

    foreach (WorkOrderStatuses::ALL as $from) {
        foreach (WorkOrderStatuses::ALL as $to) {
            // the actions that could lead to `$to` from anywhere: each is tried in `$from`
            foreach (array_keys($actionsTo[$to]) as $action) {
                $id = orderAt($this, $from);
                $count = fn (): int => $this->a->run(fn () => WorkOrderStatusHistory::query()->where('work_order_id', $id)->count());
                $rows = $count();
                try {
                    $after = Flow::do($this->a, $id, $action, ['technician_id' => $this->tech]);
                    $made["$from>$after->status"] = true;
                } catch (ProblemException $e) {
                    expect($e->problemCode)->toBeIn(['invalid_status_transition', 'work_order_locked']);
                    expect($count())->toBe($rows)->and($this->a->run(fn () => WorkOrder::query()->whereKey($id)->value('status')))->toBe($from);
                    $refused++;
                }
            }
        }
    }

    $expected = array_values(array_map(fn (array $t): string => "$t[from]>$t[to]", Workflow::TRANSITIONS));
    expect(array_keys($made))->toEqualCanonicalizing($expected)->and($refused)->toBeGreaterThan(46);
});

test('AC-WO-22-03 (BR-WO-T-FINAL, BR-WO-31): a closed and a cancelled order accept no action at all: 409 work_order_locked, whoever asks, whatever the status the client thinks it is', function (): void {
    foreach (['closed', 'cancelled'] as $terminal) {
        $id = orderAt($this, $terminal);
        foreach (Workflow::actions() as $action) {
            foreach ([$terminal, 'open', 'in_progress'] as $expected) {
                $this->owner->post("/api/v1/work-orders/$id/transitions", [...Flow::body($action, $terminal, $this->tech), 'expected_status' => $expected])
                    ->assertStatus(409)->assertJsonPath('code', 'work_order_locked')->assertJsonPath('current_status', $terminal)->assertJsonPath('allowed_actions', []);
            }
        }
        expect($this->a->run(fn () => WorkOrder::query()->whereKey($id)->value('status')))->toBe($terminal);
    }
});

test('T19 does not exist: open to scheduled in one step is a 409 (schedule and reschedule_visit are not valid from open)', function (): void {
    $id = orderAt($this, 'open');

    foreach (['schedule', 'reschedule_visit'] as $action) {
        $this->owner->post("/api/v1/work-orders/$id/transitions", Flow::body($action, 'open', $this->tech))->assertStatus(409)->assertJsonPath('code', 'invalid_status_transition');
    }
    expect(Workflow::TRANSITIONS)->not->toHaveKey('T19')->and($this->a->run(fn () => WorkOrder::query()->whereKey($id)->value('status')))->toBe('open');
});

test('AC-WO-22-04 (BR-WO-25): PATCH never moves the status, even when it is the only thing asked', function (): void {
    $id = orderAt($this, 'completed');

    $this->owner->patch("/api/v1/work-orders/$id", ['status' => 'closed'])->assertStatus(422)->assertJsonPath('errors.status.0.code', 'field_not_allowed');

    expect($this->a->run(fn () => WorkOrder::query()->whereKey($id)->value('status')))->toBe('completed');
});

test('the statuses of the matrix are the eight of the workflow, and every status has an action that leads to it', function (): void {
    $statuses = array_values(array_unique(array_merge(...array_values(array_map(fn (array $t): array => [$t['from'], $t['to']], Workflow::TRANSITIONS)))));

    expect($statuses)->toEqualCanonicalizing(WorkOrderStatuses::ALL)
        // the terminal ones have no way out
        ->and(array_filter(Workflow::TRANSITIONS, fn (array $t): bool => in_array($t['from'], WorkOrderStatuses::LOCKED, true)))->toBe([])
        ->and(Workflow::resolve('cancel', 'completed'))->toBeNull()
        ->and(Workflow::resolve('reopen', 'closed'))->toBeNull();
});

test('every Action that changes the status goes through TransitionWorkOrder: nothing else writes `status` (architecture)', function (): void {
    $writers = [];
    $directory = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path('Modules')));
    foreach ($directory as $file) {
        // `status_changed_at` is written with every change of status, so the files that write it are the ones that can move the status
        if ($file->isFile() && str_ends_with($file->getFilename(), '.php') && preg_match("/'status' =>[^;]*'status_changed_at' => \\\$/", (string) file_get_contents($file->getPathname())) === 1) {
            $writers[] = str_replace(app_path('Modules').'/', '', $file->getPathname());
        }
    }
    sort($writers);

    // `CreateWorkOrder` writes `open` once (the creation is not a transition, 6.2); the matrix of the transition action is the rest
    expect($writers)->toBe(['WorkOrders/Actions/CreateWorkOrder.php', 'WorkOrders/Actions/TransitionWorkOrder.php']);
    expect(app(TransitionWorkOrder::class))->toBeInstanceOf(TransitionWorkOrder::class);
});

test('AC-WO-22-05 (BR-WO-33): nothing automatic changes an order: no scheduled task, command, job or listener mentions the orders', function (): void {
    $schedule = app(Schedule::class);
    $described = array_map(fn ($event): string => strtolower(($event->command ?? '').' '.($event->description ?? '')), $schedule->events());
    expect($described)->not->toBeEmpty();
    foreach ($described as $text) {
        expect($text)->not->toContain('order');
    }

    // the classes that the scheduler, the queue and the events run (commands, jobs, listeners) do not name the model or the table of the orders (the cleanup of the attachments names the table of the attachments, which is not the order)
    $mentions = [];
    $directory = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path()));
    foreach ($directory as $file) {
        $path = $file->getPathname();
        if ($file->isFile() && str_ends_with($path, '.php') && preg_match('#/(Console|Jobs|Listeners)/#', $path) === 1
            && preg_match('/\bWorkOrder\b|\bwork_orders\b/', (string) file_get_contents($path)) === 1) {
            $mentions[] = str_replace(app_path().'/', '', $path);
        }
    }
    expect($mentions)->toBe([]);
});
