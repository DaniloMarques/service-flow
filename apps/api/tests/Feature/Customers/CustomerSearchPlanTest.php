<?php

use App\Modules\Customers\Queries\CustomerListing;
use App\Modules\Tenancy\TenantContext;
use App\Support\Http\Listing\PageQuery;
use App\Support\Http\Listing\Sorting;
use Illuminate\Support\Facades\DB;
use Tests\Support\Cleanup;
use Tests\Support\Tenants;

// R-15: does the trigram index of customers.search_text serve the partial search UNDER ROW LEVEL SECURITY,
// as sf_app, at a realistic volume? Operators that are not leakproof (LIKE is not) may be kept from the index by the policy of the
// table. The plans are asserted here and written to the file named by EXPLAIN_OUT.
// Volume: 5000 customers in each of two companies and 20 in a third (a big tenant, a neighbour of the same size, and a small one).

beforeEach(function (): void {
    Cleanup::all();
    $this->big = Tenants::create('Empresa Grande');
    $this->neighbour = Tenants::create('Empresa Vizinha');
    $this->small = Tenants::create('Empresa Pequena');
    $owner = DB::connection('pgsql_owner');

    foreach ([[$this->big, 5000], [$this->neighbour, 5000], [$this->small, 20]] as [$tenant, $rows]) {
        $owner->unprepared("select set_config('app.company_id', '{$tenant->id()}', false)");
        $owner->insert(<<<'SQL'
            insert into customers (company_id, type, name, trade_name, email, phone, created_by)
            select ?::uuid, case when gs % 3 = 0 then 'company' else 'individual' end,
                   (array['Maria','João','Ana','Pedro','Carla','José','Fernanda','Lucas','Beatriz','Rafael'])[1 + gs % 10] || ' '
                     || (array['Silva','Souza','Oliveira','Lima','Pereira','Costa','Ribeiro','Almeida','Nunes','Barbosa'])[1 + (gs / 10) % 10] || ' ' || gs,
                   case when gs % 3 = 0 then 'Condomínio ' || (array['Aurora','Águas Claras','Jardins','Bela Vista'])[1 + gs % 4] || ' ' || gs end,
                   'contato' || gs || '@' || (array['example.test','empresa.test','casa.test'])[1 + gs % 3],
                   '55119' || lpad(((gs * 7919) % 100000000)::text, 8, '0'),
                   ?::uuid
            from generate_series(1, ?) gs
            SQL, [$tenant->id(), $tenant->owner->getKey(), $rows]);
    }
    // The same rows in a table without row level security and with the same indexes: what the planner does when no policy is in the way
    $owner->unprepared('reset app.company_id; drop table if exists tests_customers_plain; create table tests_customers_plain as select * from customers where false');
    foreach ([$this->big, $this->neighbour, $this->small] as $tenant) {
        $owner->unprepared("select set_config('app.company_id', '{$tenant->id()}', false)");
        $owner->unprepared('insert into tests_customers_plain select * from customers');
    }
    $owner->unprepared('reset app.company_id; create index tests_customers_plain_company on tests_customers_plain (company_id, created_by)');
    $owner->unprepared('create index tests_customers_plain_trgm on tests_customers_plain using gin (search_text gin_trgm_ops); analyze customers; analyze tests_customers_plain');
});

afterEach(function (): void {
    DB::connection('pgsql_owner')->unprepared('reset app.company_id; drop table if exists tests_customers_plain');
    Cleanup::all();
});

/** The plan (text) of a query as the given connection runs it; sf_app (`pgsql`) runs inside the tenant context of the company. */
function customerPlan(string $connection, string $companyId, string $sql, array $bindings): string
{
    $run = fn () => collect(DB::connection($connection)->select('explain (analyze, buffers, costs off, timing off) '.$sql, $bindings))->pluck('QUERY PLAN')->implode("\n");

    return $connection === 'pgsql' ? app(TenantContext::class)->run($companyId, $run) : $run();
}

test('under RLS the search of SCR-14 is a scan of the rows of the own company through the company index, never of the neighbours, and it is fast at the volume of DEMO-M', function (): void {
    $out = [];
    $problems = [];
    $cases = [
        'name, selective fragment' => '%condomínio águas claras 3%',
        'name, surname and number' => '%ribeiro 4999%',
        'e-mail fragment' => '%contato4242@%',
        'phone digits' => '%5511912345%',
        'name, common fragment' => '%silva%',
    ];

    foreach ($cases as $label => $pattern) {
        $rls = customerPlan('pgsql', $this->big->id(), 'select id from customers where search_text like ? and deleted_at is null', [$pattern]);
        $plain = customerPlan('pgsql_owner', $this->big->id(), 'select id from tests_customers_plain where company_id = ? and search_text like ? and deleted_at is null', [$this->big->id(), $pattern]);
        $out[] = "== $label ($pattern)\n-- sf_app, FORCE RLS\n$rls\n-- the same rows in a table with no RLS and the same indexes, company_id in the query\n$plain\n";

        preg_match('/Rows Removed by Filter: (\d+)/', $rls, $removed);
        preg_match('/Execution Time: ([\d.]+) ms/', $rls, $time);
        // never a read of the 5000 rows of the neighbour: at most the 5000 of the own company
        if (str_contains($rls, 'Seq Scan') || ! str_contains($rls, 'customers_company_id_created_by_index') || (int) ($removed[1] ?? 0) > 5000 || (float) ($time[1] ?? 9999) > 100) {
            $problems[] = $label;
        }
        // the canary of R-15: the policy keeps the trigram index out of the plan. If this changes (a new PostgreSQL), the document must change.
        if (str_contains($rls, 'customers_search_trgm')) {
            $problems[] = "$label: the trigram index is used under RLS now, update the notes of this test";
        }
        if (! str_contains($plain, 'tests_customers_plain_trgm') && in_array($label, ['name, surname and number', 'e-mail fragment', 'phone digits'], true)) {
            $problems[] = "$label: the trigram index is not used even with no RLS";
        }
    }

    // The query of the application itself (list, search, sort and page), as the controller builds it
    $page = new PageQuery(1, 25, Sorting::parse('name'));
    [$sql, $bindings] = app(TenantContext::class)->run($this->big->id(), function () use ($page): array {
        $query = app(CustomerListing::class)->filtered(['search' => 'condomínio águas claras 3'], $page)->limit(25);

        return [$query->toSql(), $query->getBindings()];
    });
    $real = customerPlan('pgsql', $this->big->id(), $sql, $bindings);
    $out[] = "== the query of GET /customers?search=condomínio águas claras 3\n$sql\n$real\n";

    if (($file = getenv('EXPLAIN_OUT')) !== false && $file !== '') {
        file_put_contents($file, implode("\n", $out));
    }
    expect($problems)->toBe([])->and($real)->toContain('customers_company_id_created_by_index')->not->toContain('Seq Scan on customers');
});

test('why the index is out: the policy compares company_id with a setting, and LIKE is not leakproof', function (): void {
    $flags = collect(DB::select("select proname, proleakproof from pg_proc where proname in ('textlike', 'texticlike', 'texteq', 'uuid_eq') and pronamespace = 'pg_catalog'::regnamespace"))->pluck('proleakproof', 'proname');

    if (($file = getenv('EXPLAIN_OUT')) !== false && $file !== '') {
        file_put_contents($file, "\n== leakproof flags\n".json_encode($flags)."\n", FILE_APPEND);
    }
    // LIKE and ILIKE leak what they compare, so they cannot be handed to an index before the policy has filtered the rows; only a
    // superuser can mark a function leakproof, and the application owns no superuser
    expect($flags['textlike'])->toBeFalse()->and($flags['texticlike'])->toBeFalse()->and($flags['uuid_eq'])->toBeTrue();
});

test('the results under RLS are those of the company only, whatever the plan', function (): void {
    $names = app(TenantContext::class)->run($this->small->id(), fn () => DB::select("select name from customers where search_text like '%silva%'"));
    $all = app(TenantContext::class)->run($this->big->id(), fn () => DB::selectOne("select count(*) c from customers where search_text like '%silva%'")->c);

    expect(count($names))->toBe(9)->and($all)->toBe(500);
});
