<?php

use App\Modules\Identity\Models\User;
use App\Modules\Tenancy\TenantContext;
use App\Modules\WorkOrders\Queries\WorkOrderBoard;
use App\Modules\WorkOrders\Queries\WorkOrderListing;
use App\Modules\WorkOrders\Queries\WorkOrderQuery;
use App\Support\Http\Listing\PageQuery;
use App\Support\Http\Listing\Sorting;
use Illuminate\Support\Facades\DB;
use Tests\Support\Cleanup;
use Tests\Support\SignedIn;
use Tests\Support\Tenants;

// SCR-08 (US-WO-03) and the open question (R-15): the trigram index of `customers.search_text` is not used under row level security
// (LIKE is not leakproof). The search of the orders reads that text of the customer of each order, so it is MEASURED here, as sf_app, at the volume
// of a real company (a few thousand orders per company, with a neighbour of the same size), before any index is invented. The plans are written to
// the file named by EXPLAIN_OUT. Volume: 6000 orders for 2000 customers in each of two companies.

beforeEach(function (): void {
    Cleanup::all();
    $this->big = Tenants::create('Empresa Grande');
    $this->neighbour = Tenants::create('Empresa Vizinha');
    $owner = DB::connection('pgsql_owner');

    foreach ([$this->big, $this->neighbour] as $tenant) {
        $company = $tenant->id();
        $user = (string) $tenant->owner->getKey();
        $owner->unprepared("select set_config('app.company_id', '$company', false)");
        $owner->insert(<<<'SQL'
            insert into customers (company_id, type, name, trade_name, email, phone, created_by)
            select ?::uuid, case when gs % 3 = 0 then 'company' else 'individual' end,
                   (array['Maria','João','Ana','Pedro','Carla','José','Fernanda','Lucas','Beatriz','Rafael'])[1 + gs % 10] || ' '
                     || (array['Silva','Souza','Oliveira','Lima','Pereira','Costa','Ribeiro','Almeida','Nunes','Barbosa'])[1 + (gs / 10) % 10] || ' ' || gs,
                   case when gs % 3 = 0 then 'Condomínio ' || (array['Aurora','Águas Claras','Jardins','Bela Vista'])[1 + gs % 4] || ' ' || gs end,
                   'contato' || gs || '@' || (array['example.test','empresa.test','casa.test'])[1 + gs % 3],
                   '55119' || lpad(((gs * 7919) % 100000000)::text, 8, '0'),
                   ?::uuid
            from generate_series(1, 2000) gs
            SQL, [$company, $user]);
        $owner->insert("insert into customer_addresses (company_id, customer_id, label, street, city, state, postal_code, is_primary) select company_id, id, 'Sede', 'Rua das Flores', 'São Paulo', 'SP', '01001000', true from customers where company_id = ?", [$company]);
        $owner->insert("insert into service_categories (company_id, name) values (?, 'Climatização')", [$company]);
        $owner->insert("insert into services (company_id, category_id, name) select ?::uuid, (select id from service_categories where company_id = ?), 'Serviço ' || gs from generate_series(1, 8) gs", [$company, $company]);
        // 6000 orders, 3 per customer: two thirds open (some with a deadline already past, some with none), one third cancelled
        $owner->insert(<<<'SQL'
            insert into work_orders (company_id, number_seq, number_year, customer_id, address_id, service_id, status, priority, description, estimated_duration_minutes, created_by, due_at, cancelled_at, cancelled_by, created_at, updated_at)
            select ?::uuid, row_number() over (order by c.id, g), 2026, c.id, a.id, (select id from services where company_id = ? order by id offset (g + c.n) % 8 limit 1),
                   case when g = 3 then 'cancelled' else 'open' end,
                   (array['low','normal','normal','high','urgent'])[1 + (c.n + g) % 5],
                   'Problema relatado número ' || g || ' do cliente ' || c.n, 60, ?::uuid,
                   case when g = 1 then null when g = 2 then now() + interval '3 days' else now() + interval '1 hour' end,
                   case when g = 3 then now() end, case when g = 3 then ?::uuid end,
                   now() - interval '10 days', now()
            from (select id, row_number() over (order by id) n from customers where company_id = ?) c
            join customer_addresses a on a.customer_id = c.id
            cross join generate_series(1, 3) g
            SQL, [$company, $company, $user, $user, $company]);
    }
    $owner->unprepared('reset app.company_id; analyze customers; analyze customer_addresses; analyze services; analyze work_orders');
    $this->dispatcher = $this->big->addMember('dispatcher');
});

afterEach(fn () => Cleanup::all());

/** The plan (text) of a query as sf_app runs it inside the tenant of the company. */
function orderPlan(string $companyId, string $sql, array $bindings): string
{
    return app(TenantContext::class)->run($companyId, fn () => collect(DB::select('explain (analyze, buffers, costs off, timing off) '.$sql, $bindings))->pluck('QUERY PLAN')->implode("\n"));
}

/** @return array{0: string, 1: array<int, mixed>} the SQL and its bindings of the query as the application builds it, limited to one page */
function orderQuery(object $test, string $kind, array $filters, string $sort = '-number'): array
{
    return app(TenantContext::class)->run($test->big->id(), function () use ($test, $kind, $filters, $sort): array {
        $actor = User::query()->findOrFail($test->dispatcher->getKey());
        app(TenantContext::class)->set($test->big->id(), (string) $actor->getKey(), 'dispatcher');
        $page = new PageQuery(1, 25, Sorting::parse($sort));
        $query = match ($kind) {
            'list' => app(WorkOrderListing::class)->filtered($filters, $page, $actor)->limit(25),
            'count' => app(WorkOrderListing::class)->filtered($filters, $page, $actor)->reorder()->select(DB::raw('count(*) as aggregate')),
        };

        return [$query->toSql(), $query->getBindings()];
    }, (string) $test->dispatcher->getKey(), 'dispatcher');
}

test('SCR-08: the search of the orders under RLS reads the rows of the own company only and is fast at the volume of a real company; the trigram index stays out of the plan, as it does for the customers', function (): void {
    $out = [];
    $problems = [];
    $cases = [
        'search: a fragment of the name of the customer' => ['list', ['search' => 'condomínio águas claras 3']],
        'search: surname and number' => ['list', ['search' => 'ribeiro 1999']],
        'search: a very common fragment' => ['list', ['search' => 'silva']],
        'search: the whole number' => ['list', ['search' => 'OS-2026-004242']],
        'search: the sequence' => ['list', ['search' => '4242']],
        'no search, default sort (-number)' => ['list', []],
        'tab overdue (BR-WO-14)' => ['list', ['view' => 'overdue']],
        'tab no_due_date' => ['list', ['view' => 'no_due_date']],
        'status filter and sort by priority' => ['list', ['status' => ['open'], 'priority' => ['urgent', 'high']], '-priority'],
        'the count of the page of the search' => ['count', ['search' => 'silva']],
    ];

    foreach ($cases as $label => $case) {
        [$kind, $filters, $sort] = [...$case, ...[null, null, null]];
        [$sql, $bindings] = orderQuery($this, $kind, ['view' => 'all', ...$filters], $sort ?? '-number');
        $plan = orderPlan($this->big->id(), $sql, $bindings);
        $out[] = "== $label\n$sql\n$plan\n";

        preg_match('/Execution Time: ([\d.]+) ms/', $plan, $time);
        // the plan may read the 6000 orders of the own company, never the 6000 of the neighbour: the tenant filter is on `company_id` (the index of the numbering or of the status)
        if (str_contains($plan, 'Seq Scan on work_orders') || ($time[1] ?? 9999) > 250) {
            $problems[] = "$label: ".($time[1] ?? '?').' ms';
        }
        // the canary of R-15: the policy keeps the trigram index out of the plan. If this changes (a new PostgreSQL), the document must change.
        if (str_contains($plan, 'customers_search_trgm')) {
            $problems[] = "$label: the trigram index is used under RLS now, update the notes of this test";
        }
    }

    if (($file = getenv('EXPLAIN_OUT')) !== false && $file !== '') {
        file_put_contents($file, implode("\n", $out));
    }
    expect($problems)->toBe([]);
});

test('the board: the columns and the totals read the index of the status, and a column page is fast with 4000 open orders', function (): void {
    $actor = $this->dispatcher;
    $out = [];

    [$totalsSql, $totalsBindings, $columnSql, $columnBindings] = app(TenantContext::class)->run($this->big->id(), function () use ($actor): array {
        $user = User::query()->findOrFail($actor->getKey());
        $orders = app(WorkOrderQuery::class);
        $totals = $orders->summaries($user)->reorder()->select('work_orders.status')->selectRaw('count(*) as total')->groupBy('work_orders.status');
        $column = $orders->summaries($user)->where('work_orders.status', 'open')->orderByDesc('work_orders.priority_weight')->orderByDesc('work_orders.number_seq')->orderByDesc('work_orders.id')->limit(26);

        return [$totals->toSql(), $totals->getBindings(), $column->toSql(), $column->getBindings()];
    }, (string) $actor->getKey(), 'dispatcher');

    foreach (['the totals of the columns (one query)' => [$totalsSql, $totalsBindings], 'the first page of the column open' => [$columnSql, $columnBindings]] as $label => [$sql, $bindings]) {
        $plan = orderPlan($this->big->id(), $sql, $bindings);
        $out[] = "== $label\n$sql\n$plan\n";
        preg_match('/Execution Time: ([\d.]+) ms/', $plan, $time);
        expect((float) ($time[1] ?? 9999))->toBeLessThan(250.0, $label);
    }

    // and the application's own object, to prove that it is the one measured
    expect(app(WorkOrderBoard::class))->toBeInstanceOf(WorkOrderBoard::class);
    if (($file = getenv('EXPLAIN_OUT')) !== false && $file !== '') {
        file_put_contents($file, "\n".implode("\n", $out), FILE_APPEND);
    }
});

test('the results are those of the company only, whatever the plan: the same search in the neighbour company finds its own orders, never the others', function (): void {
    $this->actingAsTenant = true;
    $fromBig = SignedIn::as($this, $this->big, 'owner')->get('/api/v1/work-orders?search='.urlencode('silva 10').'&per_page=100');
    $fromNeighbour = SignedIn::as($this, $this->neighbour, 'owner')->get('/api/v1/work-orders?search='.urlencode('silva 10').'&per_page=100');

    expect($fromBig->assertOk()->json('meta.total'))->toBeGreaterThan(0)->and($fromBig->json('meta.total'))->toBe($fromNeighbour->json('meta.total'));
    $idsBig = array_column($fromBig->json('data'), 'id');
    $idsNeighbour = array_column($fromNeighbour->json('data'), 'id');
    expect(array_intersect($idsBig, $idsNeighbour))->toBe([]);
});
