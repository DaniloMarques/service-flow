<?php

use App\Modules\Identity\Models\Invitation;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Tests\Support\Sql;
use Tests\Support\Tenants;

// The database side of the invitations (data-model.md 5.4 and 7.8): in production (the function owned by sf_maintenance is the
// only door without a tenant), the sweep of old invitations (AC-TEN-08-02) and the constraints of the table.

uses(DatabaseTransactions::class);

beforeEach(function (): void {
    $this->a = Tenants::create('Empresa A');
    $this->b = Tenants::create('Empresa B');

    $this->insert = function (object $tenant, string $email, array $overrides = []): string {
        return $tenant->run(fn () => Invitation::query()->create([
            'email' => $email, 'role_key' => 'technician', 'token_hash' => hash('sha256', $email), 'expires_at' => now()->addDays(7),
            'created_by' => $tenant->owner->getKey(), ...$overrides,
        ])->getKey());
    };

    // The SQLSTATE of an insert that the database refuses. The attempt runs inside the tenant context: leaving it with the
    // transaction aborted would make the context drop the connection (and the transaction of the test with it).
    $this->refused = function (object $tenant, string $email, array $overrides = []): ?string {
        return $tenant->run(fn () => Sql::state(fn () => Invitation::query()->create([
            'email' => $email, 'role_key' => 'technician', 'token_hash' => hash('sha256', $email), 'expires_at' => now()->addDays(7),
            'created_by' => $tenant->owner->getKey(), ...$overrides,
        ])));
    };
});

test('auth_find_invitation answers one exact hash, for sf_app without a tenant, owned by sf_maintenance; the table itself shows nothing without a tenant', function (): void {
    $id = ($this->insert)($this->a, 'achado@example.test');
    ($this->insert)($this->b, 'outro@example.test');

    $owner = DB::connection('pgsql_owner')->selectOne("select pg_get_userbyid(proowner) as owner, prosecdef from pg_proc where proname = 'auth_find_invitation'");
    expect($owner->owner)->toBe('sf_maintenance')->and($owner->prosecdef)->toBeTrue()
        // the table is closed to sf_app without a tenant: the function is the only way in
        ->and(DB::table('invitations')->count())->toBe(0);

    $found = DB::select('select * from auth_find_invitation(?)', [hash('sha256', 'achado@example.test')]);
    expect($found)->toHaveCount(1)->and($found[0]->id)->toBe($id)->and($found[0]->company_id)->toBe($this->a->id())
        ->and(array_keys((array) $found[0]))->toBe(['id', 'company_id', 'email', 'role_key', 'expires_at', 'accepted_at', 'created_by'])
        // never the hash, never the other columns
        ->and(DB::select('select * from auth_find_invitation(?)', [hash('sha256', 'nao existe')]))->toBe([])
        ->and(DB::select('select * from auth_find_invitation(?)', [substr(hash('sha256', 'achado@example.test'), 0, 63).'0']))->toBe([]);
});

test('the two functions can be executed by sf_app and not by PUBLIC', function (): void {
    $privileges = DB::connection('pgsql_owner')->select("select has_function_privilege('public', 'auth_find_invitation(char)', 'EXECUTE') as p, has_function_privilege('sf_app', 'auth_find_invitation(char)', 'EXECUTE') as a, has_function_privilege('public', 'prune_old_invitations()', 'EXECUTE') as pp");

    expect($privileges[0]->p)->toBeFalse()->and($privileges[0]->a)->toBeTrue()->and($privileges[0]->pp)->toBeFalse();
});

test('AC-TEN-08-02: the sweep removes the invitations expired or accepted more than 30 days ago, of every company, and keeps the others', function (): void {
    $expired31 = ($this->insert)($this->a, 'expirado.31@example.test', ['expires_at' => now()->subDays(31)]);
    $accepted31 = ($this->insert)($this->b, 'aceito.31@example.test', ['accepted_at' => now()->subDays(31), 'accepted_user_id' => $this->b->owner->getKey(), 'expires_at' => now()->subDays(24)]);
    $pending = ($this->insert)($this->a, 'pendente@example.test');
    $expired5 = ($this->insert)($this->a, 'expirado.5@example.test', ['expires_at' => now()->subDays(5)]);
    $accepted5 = ($this->insert)($this->b, 'aceito.5@example.test', ['accepted_at' => now()->subDays(5), 'accepted_user_id' => $this->b->owner->getKey()]);

    $this->artisan('invitations:prune')->expectsOutput('Pruned 2 old invitations.')->assertSuccessful();

    expect($this->a->run(fn () => Invitation::query()->pluck('id')->all()))->toEqualCanonicalizing([$pending, $expired5])->not->toContain($expired31)
        ->and($this->b->run(fn () => Invitation::query()->pluck('id')->all()))->toBe([$accepted5])->not->toContain($accepted31);
    expect(Artisan::call('invitations:prune'))->toBe(0);
});

test('the sweep is scheduled daily', function (): void {
    $this->artisan('schedule:list')->expectsOutputToContain('invitations:prune')->assertSuccessful();
});

test('the table refuses what the schema promises: one pending invitation per e-mail and company, one token hash, lowercase e-mail, no owner role', function (): void {
    ($this->insert)($this->a, 'unico@example.test');

    // same e-mail pending again in A: refused; in B it is another company and is fine
    expect(($this->refused)($this->a, 'unico@example.test', ['token_hash' => hash('sha256', 'outro')]))->toBe('23505');
    ($this->insert)($this->b, 'unico@example.test', ['token_hash' => hash('sha256', 'b-unico')]);

    // an accepted invitation does not block a new one for the same e-mail
    $this->a->run(fn () => Invitation::query()->update(['accepted_at' => now(), 'accepted_user_id' => $this->a->owner->getKey()]));
    ($this->insert)($this->a, 'unico@example.test', ['token_hash' => hash('sha256', 'a-de-novo')]);

    expect(($this->refused)($this->a, 'mesmo.hash@example.test', ['token_hash' => hash('sha256', 'b-unico')]))->toBe('23505')
        ->and(($this->refused)($this->a, 'Maiuscula@Example.test'))->toBe('23514')
        ->and(($this->refused)($this->a, 'dono@example.test', ['role_key' => 'owner']))->toBe('23514')
        ->and(($this->refused)($this->a, 'cliente@example.test', ['role_key' => 'customer']))->toBe('23514');
});

test('the creator must be a member of the same company (composite foreign key, BR-TEN-05)', function (): void {
    expect(($this->refused)($this->a, 'forjado@example.test', ['created_by' => $this->b->owner->getKey()]))->toBe('23503');
});
