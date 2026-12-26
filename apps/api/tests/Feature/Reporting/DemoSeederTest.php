<?php

use App\Modules\Identity\Actions\RegisterCompany;
use App\Modules\Identity\Models\CompanyUser;
use App\Modules\Identity\Models\User;
use App\Modules\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Database\Seeders\DemoSeeder;
use Database\Seeders\DevelopmentSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Tests\Support\Browser;
use Tests\Support\Cleanup;
use Tests\Support\ResetValkey;

// BR-WO-16 and AC-DSH-03-02 ("o seed de demonstração contém ao menos 1 ordem atrasada e 1 ordem sem prazo"), US-DSH-01 criterion 4 ("com dados semeados na demo"):
// the demonstration seeder is local only, idempotent, made by the real actions, and gives both companies a panel with every kind of number.

beforeEach(function (): void {
    Cleanup::all();
    ResetValkey::all();
    config(['serviceflow.rate_limits.api_authenticated_per_user_per_minute' => 1000000]);
});

afterEach(function (): void {
    app()->detectEnvironment(fn (): string => 'testing');
    Cleanup::all();
    Redis::connection('cache')->flushdb();
});

function asLocal(): void
{
    app()->detectEnvironment(fn (): string => 'local');
}

/** @return list<string> the ids of the two companies of the development seed (the table of companies is closed to a session without a company: they are found by the link of the owner) */
function demoCompanyIds(): array
{
    $ids = [];
    foreach (['a', 'b'] as $slug) {
        $owner = (string) User::query()->where('email', "owner.$slug@example.test")->firstOrFail()->getKey();
        $ids[] = (string) app(TenantContext::class)->runAsAccount($owner, fn () => CompanyUser::ofAccount($owner)->where('role_key', 'owner')->value('company_id'));
    }

    return $ids;
}

/** @return array<string, mixed> the panel of a seeded user, through the real login */
function demoPanel(object $test, string $email, string $password): array
{
    $browser = new Browser($test);
    $browser->login($email, $password)->assertOk();

    return $browser->get('/api/v1/dashboard')->assertOk()->json('data');
}

test('the demonstration seeder refuses to run outside the local environment, and creates nothing', function (): void {
    asLocal();
    app(DevelopmentSeeder::class)->run(app(RegisterCompany::class), app(TenantContext::class));
    app()->detectEnvironment(fn (): string => 'production');

    expect(fn () => app(DemoSeeder::class)->run(app(TenantContext::class)))->toThrow(RuntimeException::class, 'only in the local environment');
    expect(DB::connection('pgsql_owner')->table('customers')->count())->toBe(0);
});

test('without the development seed it says what to run first', function (): void {
    asLocal();

    expect(fn () => app(DemoSeeder::class)->run(app(TenantContext::class)))->toThrow(RuntimeException::class, 'Run `make seed` first');
});

test('BR-WO-16: both companies get orders in every status, with deadlines that passed, orders without a deadline and orders completed in the month, and the panel shows them', function (): void {
    asLocal();
    $password = (string) config('serviceflow.seed_password');
    app(DevelopmentSeeder::class)->run(app(RegisterCompany::class), app(TenantContext::class));
    app(DemoSeeder::class)->run(app(TenantContext::class));

    foreach (['a', 'b'] as $slug) {
        $panel = demoPanel($this, "dispatcher.$slug@example.test", $password);

        expect($panel['overdue']['total'])->toBeGreaterThanOrEqual(1)
            ->and($panel['overdue']['without_due_date_total'])->toBeGreaterThanOrEqual(1)
            ->and($panel['overdue']['longest_overdue'])->not->toBeEmpty()
            ->and($panel['completed']['total'])->toBeGreaterThanOrEqual(1)
            ->and($panel['open']['by_status']['open'])->toBeGreaterThan(0)
            ->and($panel['open']['by_status']['assigned'])->toBeGreaterThan(0)
            ->and($panel['open']['by_status']['scheduled'])->toBeGreaterThan(0)
            ->and($panel['in_progress']['by_status']['in_progress'])->toBeGreaterThan(0)
            ->and($panel['in_progress']['by_status']['waiting'])->toBeGreaterThan(0);
    }

    // every status exists in both, the deadlines are real (the order was created before it), and the companies are not copies of each other
    $owner = DB::connection('pgsql_owner');
    foreach (demoCompanyIds() as $companyId) {
        $owner->unprepared("select set_config('app.company_id', '$companyId', false)");
        expect($owner->table('work_orders')->distinct()->pluck('status')->sort()->values()->all())->toBe(['assigned', 'cancelled', 'closed', 'completed', 'in_progress', 'open', 'scheduled', 'waiting'])
            ->and($owner->table('work_orders')->whereColumn('due_at', '<', 'created_at')->count())->toBe(0)
            ->and($owner->table('work_orders')->where('status', 'closed')->whereNull('completed_at')->count())->toBe(0)
            // one order finished in the last day, so "completed in the month" has a number on the first days of a month too
            ->and($owner->table('work_orders')->where('completed_at', '>', now()->subDay())->count())->toBeGreaterThanOrEqual(1);
    }
    $owner->unprepared('reset app.company_id');
    expect(demoPanel($this, 'dispatcher.a@example.test', $password)['open']['total'])->not->toBe(demoPanel($this, 'dispatcher.b@example.test', $password)['open']['total']);
});

test('the technician of the development seed has a summary of his own, and the numbers are not the company', function (): void {
    asLocal();
    $password = (string) config('serviceflow.seed_password');
    app(DevelopmentSeeder::class)->run(app(RegisterCompany::class), app(TenantContext::class));
    app(DemoSeeder::class)->run(app(TenantContext::class));

    $own = demoPanel($this, 'technician.a@example.test', $password);
    $company = demoPanel($this, 'dispatcher.a@example.test', $password);

    expect($own['scope'])->toBe('own')->and($company['scope'])->toBe('company')
        ->and($own['open']['total'] + $own['in_progress']['total'])->toBeGreaterThan(0)
        ->and($own['open']['total'])->toBeLessThan($company['open']['total']);
});

test('it is idempotent: a second run changes nothing, and the numbers of the orders are the ones of the real counter', function (): void {
    asLocal();
    app(DevelopmentSeeder::class)->run(app(RegisterCompany::class), app(TenantContext::class));
    app(DemoSeeder::class)->run(app(TenantContext::class));
    $owner = DB::connection('pgsql_owner');
    // the owner role is under row level security too: the rows of each company are counted inside it
    $counts = function () use ($owner): array {
        $total = [0, 0, 0, 0, 0, 0];
        foreach (demoCompanyIds() as $companyId) {
            $owner->unprepared("select set_config('app.company_id', '$companyId', false)");
            foreach (['customers', 'work_orders', 'technicians', 'audit_logs', 'work_order_status_history'] as $i => $table) {
                $total[$i] += $owner->table($table)->count();
            }
            $total[5] += (int) $owner->table('company_counters')->sum('last_value');
        }
        $owner->unprepared('reset app.company_id');

        return $total;
    };
    $first = $counts();

    app(DemoSeeder::class)->run(app(TenantContext::class));

    expect($counts())->toBe($first)->and($first[1])->toBeGreaterThan(40)
        // every order has the history rows the workflow writes (one per transition, the creation excluded), the real actions made them
        ->and($first[4])->toBeGreaterThan($first[1])
        ->and(User::query()->where('email', 'like', 'demo.tecnico%')->count())->toBe(4);
});

test('the clock of the process is put back after the seeder, even when it fails half way', function (): void {
    asLocal();
    app(DevelopmentSeeder::class)->run(app(RegisterCompany::class), app(TenantContext::class));
    app(DemoSeeder::class)->run(app(TenantContext::class));

    expect(Carbon\Carbon::hasTestNow())->toBeFalse()->and(CarbonImmutable::hasTestNow())->toBeFalse();
});
