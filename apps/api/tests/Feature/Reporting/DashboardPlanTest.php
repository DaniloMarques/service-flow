<?php

use App\Modules\Identity\Models\User;
use App\Modules\Reporting\Queries\DashboardIndicators;
use App\Modules\Reporting\Support\DashboardFilters;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Support\Facades\DB;
use Tests\Support\Browser;
use Tests\Support\Cleanup;
use Tests\Support\Orders;
use Tests\Support\Tenants;

// BR-DASH-12 and NFR-PERF-04 for the panel: the queries of `GET /dashboard` are MEASURED under row level security (as sf_app), at the volume of a real company
// (6000 orders, with a neighbour of the same size), before any index is invented. The plans go to the file named by EXPLAIN_OUT.

beforeEach(function (): void {
    Cleanup::all();
    $this->big = Tenants::create('Empresa Grande');
    $this->neighbour = Tenants::create('Empresa Vizinha');
    $this->techs = [Orders::technician($this->big), Orders::otherTechnician($this->big), Orders::otherTechnician($this->big)];
    $this->techsB = [Orders::technician($this->neighbour)];
    $owner = DB::connection('pgsql_owner');

    foreach ([[$this->big, $this->techs], [$this->neighbour, $this->techsB]] as [$tenant, $techs]) {
        $company = $tenant->id();
        $user = (string) $tenant->owner->getKey();
        $owner->unprepared("select set_config('app.company_id', '$company', false)");
        $owner->insert(<<<'SQL'
            insert into customers (company_id, type, name, email, created_by)
            select ?::uuid, 'company', 'Cliente ' || gs, 'c' || gs || '@example.test', ?::uuid from generate_series(1, 2000) gs
            SQL, [$company, $user]);
        $owner->insert("insert into customer_addresses (company_id, customer_id, label, street, city, state, postal_code, is_primary) select company_id, id, 'Sede', 'Rua das Flores', 'São Paulo', 'SP', '01001000', true from customers where company_id = ?", [$company]);
        $owner->insert("insert into service_categories (company_id, name) values (?, 'Climatização')", [$company]);
        $owner->insert("insert into services (company_id, category_id, name) select ?::uuid, (select id from service_categories where company_id = ?), 'Serviço ' || gs from generate_series(1, 8) gs", [$company, $company]);
        // 6000 orders: a month of work. About 20% open, 15% assigned or scheduled, 10% in progress or waiting, 35% completed or closed in the last 60 days, 20% cancelled;
        // a third of the active ones with a deadline already past, a third with none
        $owner->insert(<<<'SQL'
            insert into work_orders (company_id, number_seq, number_year, customer_id, address_id, service_id, technician_id, status, priority, description, estimated_duration_minutes, created_by,
                                     due_at, scheduled_at, waiting_reason, outcome, result_summary, first_started_at, completed_at, closed_at, closed_by, cancelled_at, cancelled_by, created_at, updated_at)
            select ?::uuid, gs, 2026, c.id, a.id, (select id from services where company_id = ? order by id offset gs % 8 limit 1),
                   case when s.status = 'open' or (s.status = 'cancelled' and gs % 2 = 0) then null else (?::uuid[])[1 + gs % ?] end,
                   s.status, (array['low','normal','normal','high','urgent'])[1 + gs % 5], 'Problema número ' || gs, 60, ?::uuid,
                   case when s.status in ('open','assigned','scheduled','in_progress','waiting') then case gs % 3 when 0 then now() - interval '2 days' when 1 then now() + interval '2 days' else null end else null end,
                   case when s.status = 'scheduled' then now() + interval '1 day' end,
                   case when s.status = 'waiting' then 'awaiting_parts' end,
                   case when s.status in ('completed','closed') then 'resolved' end,
                   case when s.status in ('completed','closed') then 'Serviço executado.' end,
                   case when s.status in ('in_progress','waiting','completed','closed') then now() - interval '5 days' end,
                   case when s.status in ('completed','closed') then now() - (gs % 60 || ' days')::interval end,
                   case when s.status = 'closed' then now() - interval '1 hour' end, case when s.status = 'closed' then ?::uuid end,
                   case when s.status = 'cancelled' then now() end, case when s.status = 'cancelled' then ?::uuid end,
                   now() - interval '70 days', now()
            from (select gs, (array['open','open','open','open','assigned','scheduled','scheduled','in_progress','waiting','completed','completed','completed','closed','closed','closed','cancelled','cancelled','cancelled','open','assigned'])[1 + gs % 20] as status
                  from generate_series(1, 6000) gs) s
            join (select id, row_number() over (order by id) n from customers where company_id = ?) c on c.n = 1 + s.gs % 2000
            join customer_addresses a on a.customer_id = c.id
            SQL, [$company, $company, '{'.implode(',', $techs).'}', count($techs), $user, $user, $user, $company]);
    }
    $owner->unprepared('reset app.company_id; analyze work_orders; analyze customers; analyze technicians');
    $this->dispatcher = $this->big->addMember('dispatcher');
});

afterEach(fn () => Cleanup::all());

/** @return list<array{0: string, 1: array<int, mixed>}> the statements the panel runs for a user, as the application builds them */
function dashboardStatements(object $test, string $role, array $filters = []): array
{
    $statements = [];
    $user = $role === 'technician' ? $test->big->addMember('technician') : $test->dispatcher;

    app(TenantContext::class)->run($test->big->id(), function () use (&$statements, $user, $role, $filters): void {
        $actor = User::query()->findOrFail($user->getKey());
        app(TenantContext::class)->set(app(TenantContext::class)->id(), (string) $actor->getKey(), $role);
        $filter = new DashboardFilters('2026-12-01', '2026-12-31', 'America/Sao_Paulo', $filters['technician'] ?? null, null, $filters['priority'] ?? []);

        DB::listen(function ($query) use (&$statements): void {
            if (str_contains($query->sql, 'work_orders')) {
                $statements[] = [$query->sql, $query->bindings];
            }
        });
        app(DashboardIndicators::class)->compute($actor, $filter, $role === 'technician' ? 'own' : 'company');
    }, (string) $user->getKey(), $role);

    return $statements;
}

function dashboardPlan(string $companyId, string $userId, string $role, string $sql, array $bindings): string
{
    return app(TenantContext::class)->run($companyId, fn () => collect(DB::select('explain (analyze, buffers, costs off, timing off) '.$sql, $bindings))->pluck('QUERY PLAN')->implode("\n"), $userId, $role);
}

test('BR-DASH-12: the panel reads three statements, each reads only the rows of its own company and finishes fast at 6000 orders (with a neighbour of 6000)', function (): void {
    $out = [];
    $problems = [];
    $cases = ['dispatcher, whole company' => ['dispatcher', []], 'dispatcher, filtered by priority' => ['dispatcher', ['priority' => ['urgent']]]];

    foreach ($cases as $label => [$role, $filters]) {
        $statements = dashboardStatements($this, $role, $filters);
        expect($statements)->toHaveCount(3);
        foreach ($statements as $n => [$sql, $bindings]) {
            $plan = dashboardPlan($this->big->id(), (string) $this->dispatcher->getKey(), $role, $sql, $bindings);
            $out[] = "== $label, statement ".($n + 1)."\n$sql\n$plan\n";
            preg_match('/Execution Time: ([\d.]+) ms/', $plan, $time);
            if (($time[1] ?? 9999) > 250) {
                $problems[] = "$label, statement ".($n + 1).': '.($time[1] ?? '?').' ms';
            }
            // The neighbour's rows are never read: the rows read under the index of the company are the ones of the company (6000), not the 12000 of both
            if (preg_match('/rows=(\d+) loops=1/', $plan, $rows) === 1 && (int) $rows[1] > 6000) {
                $problems[] = "$label, statement ".($n + 1).': reads '.$rows[1].' rows';
            }
        }
    }

    if (($file = getenv('EXPLAIN_OUT')) !== false && $file !== '') {
        file_put_contents($file, implode("\n", $out));
    }
    expect($problems)->toBe([]);
});

test('BR-DASH-00 a at volume: the Technician panel counts only the orders of his profile, and the numbers equal a count by hand', function (): void {
    $user = $this->big->addMember('technician');
    $profile = $this->techs[0];
    $owner = DB::connection('pgsql_owner');
    $owner->unprepared("select set_config('app.company_id', '{$this->big->id()}', false)");
    $byHand = (int) $owner->scalar("select count(*) from work_orders where company_id = ? and technician_id = ? and status in ('assigned','scheduled')", [$this->big->id(), $profile]);
    $owner->unprepared('reset app.company_id');
    $browser = new Browser($this);
    $browser->login($user->email, 'password')->assertOk();

    $response = $browser->get('/api/v1/dashboard')->assertOk();

    expect($response->json('data.scope'))->toBe('own')->and($byHand)->toBeGreaterThan(100)
        ->and($response->json('data.open.total'))->toBe($byHand);
    $company = $this->dispatcher;
    $office = new Browser($this);
    $office->login($company->email, 'password')->assertOk();
    expect($office->get('/api/v1/dashboard')->json('data.open.total'))->toBeGreaterThan($byHand * 2);
});
