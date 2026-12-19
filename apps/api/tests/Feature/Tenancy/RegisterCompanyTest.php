<?php

use App\Modules\Identity\Actions\RegisterCompany;
use App\Modules\Identity\Actions\TenantProvisioner;
use App\Modules\Identity\Models\CompanyUser;
use App\Modules\Identity\Models\Role;
use App\Modules\Tenancy\Models\Company;
use App\Modules\Tenancy\Models\CompanyCounter;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Tests\Support\Cleanup;
use Tests\Support\Sql;

// BR-TEN-11 and ISO-67: signup is atomic. Commits real data, so it cleans up through sf_owner.

beforeEach(fn () => Cleanup::all());
afterEach(fn () => Cleanup::all());

/** What is really committed, whatever the tenant: companies through sf_maintenance, users through sf_owner. */
function persisted(): array
{
    return [
        'companies' => DB::connection('maintenance')->selectOne('select count(*) c from companies')->c,
        'users' => DB::connection('pgsql_owner')->selectOne('select count(*) c from users')->c,
    ];
}

test('signup creates company, five roles, grants, counter, owner and link, and leaves the owner context', function (): void {
    $company = app(RegisterCompany::class)->handle(
        ['name' => 'Empresa Teste', 'is_demo' => true],
        ['name' => 'Dona Teste', 'email' => '  Dona@Example.TEST ', 'password' => 'fictitious-password-123'],
    );

    $context = app(TenantContext::class);
    expect($context->id())->toBe($company->getKey())->and($context->roleKey())->toBe('owner')
        ->and(persisted())->toBe(['companies' => 1, 'users' => 1]);

    $context->run($company->getKey(), function (): void {
        expect(Role::query()->count())->toBe(5)
            ->and(CompanyCounter::query()->value('last_value'))->toBe(0)
            ->and(CompanyUser::query()->where('role_key', 'owner')->count())->toBe(1)
            ->and(Company::query()->value('is_demo'))->toBeTrue()
            ->and(Company::query()->value('currency_code'))->toBe('BRL');
    });

    expect(DB::connection('pgsql_owner')->selectOne('select email from users')->email)->toBe('dona@example.test');
});

test('ISO-67: a failure while seeding the roles leaves no company, no user and no link', function (): void {
    app()->bind(TenantProvisioner::class, fn () => new class extends TenantProvisioner
    {
        public function provision(Company $company): void
        {
            parent::provision($company);

            throw new RuntimeException('injected failure after the roles were created');
        }
    });

    expect(fn () => app(RegisterCompany::class)->handle(
        ['name' => 'Empresa Falha'],
        ['name' => 'Dona Falha', 'email' => 'falha@example.test', 'password' => 'fictitious-password-123'],
    ))->toThrow(RuntimeException::class);

    expect(persisted())->toBe(['companies' => 0, 'users' => 0])
        ->and(app(TenantContext::class)->idOrNull())->toBeNull()
        ->and(Sql::session()['company'])->toBe('');
});

test('a duplicate e-mail (case insensitive, BR-USR-01) undoes the whole second signup', function (): void {
    $register = app(RegisterCompany::class);
    $register->handle(['name' => 'Primeira'], ['name' => 'Um', 'email' => 'mesmo@example.test', 'password' => 'fictitious-password-123']);

    expect(fn () => $register->handle(['name' => 'Segunda'], ['name' => 'Dois', 'email' => 'MESMO@example.test', 'password' => 'fictitious-password-123']))
        ->toThrow(UniqueConstraintViolationException::class);

    expect(persisted())->toBe(['companies' => 1, 'users' => 1])
        ->and(app(TenantContext::class)->idOrNull())->toBeNull();
});
