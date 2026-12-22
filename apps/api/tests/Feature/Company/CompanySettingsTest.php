<?php

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Tenancy\Models\Company;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Browser;
use Tests\Support\OpenApiContract;
use Tests\Support\ResetValkey;
use Tests\Support\SignedIn;
use Tests\Support\Tenants;

// US-TEN-04 (AC-TEN-04-01..03), US-NOT-02 (AC-NOT-02-01, the flag of the company) and the onboarding checklist (SCR-06).
// Every response is validated against openapi.yaml. The company never comes from the client: there is no id in these routes.

uses(DatabaseTransactions::class);

beforeEach(function (): void {
    ResetValkey::sessionsAndLimits();
    // The onboarding test invites: no job may be left in the real queue for a worker of another test to find
    Queue::fake();
    $this->a = Tenants::create('Empresa A');
    $this->b = Tenants::create('Empresa B');
});

test('every signed in role reads its own company, and never another (the id is not a parameter)', function (string $role): void {
    $browser = SignedIn::as($this, $this->a, $role);

    $response = $browser->get('/api/v1/companies/current');

    $response->assertOk()->assertJsonPath('data.id', $this->a->id())->assertJsonPath('data.name', 'Empresa A')
        ->assertJsonPath('data.has_logo', false)->assertJsonPath('data.currency_locked', false);
    OpenApiContract::assertOperation($response, 'getCurrentCompany');
    expect(json_encode($response->json()))->not->toContain($this->b->id())->not->toContain('logo_storage_key');
})->with(['owner', 'administrator', 'dispatcher', 'technician']);

test('AC-TEN-04-01: the administrator edits name, phone, address and time zone, and it is audited', function (): void {
    $browser = SignedIn::as($this, $this->a, 'administrator');

    $response = $browser->patch('/api/v1/companies/current', ['name' => 'Climatiza Sul', 'phone' => '+5511999990000', 'address' => 'Rua das Flores, 10', 'timezone' => 'America/Manaus', 'locale' => 'en']);

    $response->assertOk()->assertJsonPath('data.name', 'Climatiza Sul')->assertJsonPath('data.timezone', 'America/Manaus')->assertJsonPath('data.locale', 'en');
    OpenApiContract::assertOperation($response, 'updateCurrentCompany');

    $this->a->run(function (): void {
        $log = AuditLog::query()->where('event_type', 'company.settings_updated')->sole();
        expect($log->entity_id)->toBe($this->a->id())
            ->and($log->actor_user_id)->toBe($this->a->members['administrator']->getKey())
            ->and($log->changes['timezone'])->toEqual(['old' => 'America/Sao_Paulo', 'new' => 'America/Manaus'])
            ->and($log->changes['name'])->toEqual(['old' => 'Empresa A', 'new' => 'Climatiza Sul'])
            // The phone is personal data: the event says it changed, not to what
            ->and($log->changes['phone'])->toEqual(['changed' => true]);
    });

    // B is untouched
    expect($this->b->run(fn () => Company::query()->first()->name))->toBe('Empresa B');
});

test('a field that did not change records no event, and null clears phone and address', function (): void {
    $browser = SignedIn::as($this, $this->a, 'owner');
    $browser->patch('/api/v1/companies/current', ['phone' => '+5511999990000'])->assertOk();

    $browser->patch('/api/v1/companies/current', ['name' => 'Empresa A'])->assertOk();
    $cleared = $browser->patch('/api/v1/companies/current', ['phone' => null, 'address' => null]);

    $cleared->assertOk()->assertJsonPath('data.phone', null)->assertJsonPath('data.address', null);
    expect($this->a->run(fn () => AuditLog::query()->where('event_type', 'company.settings_updated')->count()))->toBe(2);
});

test('AC-TEN-04-03: only company.settings edits the company', function (string $role, int $status): void {
    $browser = SignedIn::as($this, $this->a, $role);

    $response = $browser->patch('/api/v1/companies/current', ['name' => 'Novo Nome']);

    $response->assertStatus($status);
    if ($status === 403) {
        OpenApiContract::assertOperation($response, 'updateCurrentCompany', 403);
        expect($this->a->run(fn () => Company::query()->first()->name))->toBe('Empresa A');
    }
})->with([['owner', 200], ['administrator', 200], ['dispatcher', 403], ['technician', 403]]);

test('422 for a time zone, currency, locale or name that is not valid, for an empty body and for fields the contract does not know', function (): void {
    $browser = SignedIn::as($this, $this->a, 'owner');

    $response = $browser->patch('/api/v1/companies/current', ['timezone' => 'Marte/Olimpo', 'currency_code' => 'XXX', 'locale' => 'fr', 'name' => 'A']);

    $response->assertStatus(422)->assertJsonPath('errors.timezone.0.code', 'invalid_choice')->assertJsonPath('errors.currency_code.0.code', 'invalid_choice')
        ->assertJsonPath('errors.locale.0.code', 'invalid_choice')->assertJsonPath('errors.name.0.code', 'too_short');
    OpenApiContract::assertOperation($response, 'updateCurrentCompany', 422);

    $browser->patch('/api/v1/companies/current', [])->assertStatus(422)->assertJsonPath('errors.name.0.code', 'required');
    $browser->patch('/api/v1/companies/current', ['currency_code' => 'brl'])->assertStatus(422)->assertJsonPath('errors.currency_code.0.code', 'invalid_format');
    // company_id and the logo key are not fields: the closed schema refuses them (BR-SEC-01)
    $browser->patch('/api/v1/companies/current', ['name' => 'Valido', 'company_id' => $this->b->id(), 'logo_storage_key' => 'x'])
        ->assertStatus(422)->assertJsonPath('errors.company_id.0.code', 'field_not_allowed')->assertJsonPath('errors.logo_storage_key.0.code', 'field_not_allowed');
});

test('AC-TEN-04-02: the currency cannot change once a monetary value exists (409), and the same currency is still accepted', function (): void {
    $browser = SignedIn::as($this, $this->a, 'owner');

    $browser->patch('/api/v1/companies/current', ['currency_code' => 'USD'])->assertOk()->assertJsonPath('data.currency_code', 'USD');

    // Set when the first material cost is recorded
    $this->a->run(fn () => Company::query()->update(['currency_locked_at' => now()]));

    $locked = $browser->patch('/api/v1/companies/current', ['currency_code' => 'EUR']);
    $locked->assertStatus(409)->assertJsonPath('code', 'currency_locked');
    OpenApiContract::assertOperation($locked, 'updateCurrentCompany', 409);

    $browser->patch('/api/v1/companies/current', ['currency_code' => 'USD', 'timezone' => 'America/Recife'])->assertOk()
        ->assertJsonPath('data.currency_locked', true)->assertJsonPath('data.timezone', 'America/Recife');
    expect($this->a->run(fn () => Company::query()->first()->currency_code))->toBe('USD');
});

test('AC-NOT-02-01: the company tells the interface whether e-mail is real or a demonstration', function (string $mailer, string $mode): void {
    config(['mail.default' => $mailer]);
    $browser = SignedIn::as($this, $this->a, 'owner');

    $browser->get('/api/v1/companies/current')->assertJsonPath('data.email_delivery_mode', $mode);
})->with([['smtp', 'live'], ['log', 'demo'], ['array', 'demo']]);

test('the onboarding checklist is derived from the data, and only company.settings reads it', function (): void {
    $owner = SignedIn::as($this, $this->a, 'owner');

    $empty = $owner->get('/api/v1/companies/current/onboarding');
    $empty->assertOk()->assertJsonPath('data.completed', false)->assertExactJson(['data' => ['completed' => false, 'steps' => [
        ['key' => 'company_profile', 'done' => false], ['key' => 'team', 'done' => false],
        ['key' => 'services', 'done' => false], ['key' => 'first_customer', 'done' => false],
    ]]]);
    OpenApiContract::assertOperation($empty, 'getOnboarding');

    $owner->patch('/api/v1/companies/current', ['phone' => '+5511999990000'])->assertOk();
    $owner->post('/api/v1/invitations', ['email' => 'nova.pessoa@example.test', 'role_key' => 'dispatcher'])->assertCreated();

    $progress = $owner->get('/api/v1/companies/current/onboarding');
    expect(array_column($progress->json('data.steps'), 'done'))->toBe([true, true, false, false]);

    // B has nothing of this
    $other = SignedIn::as($this, $this->b, 'owner');
    expect(array_column($other->get('/api/v1/companies/current/onboarding')->json('data.steps'), 'done'))->toBe([false, false, false, false]);

    foreach (['dispatcher', 'technician'] as $role) {
        SignedIn::as($this, $this->a, $role)->get('/api/v1/companies/current/onboarding')->assertForbidden();
    }
});

test('401 without a session, with the problem of the contract', function (): void {
    $browser = new Browser($this);

    foreach (['/api/v1/companies/current', '/api/v1/companies/current/onboarding', '/api/v1/companies/current/logo'] as $uri) {
        $browser->get($uri)->assertUnauthorized()->assertJsonPath('code', 'unauthenticated');
    }
    OpenApiContract::assertOperation($browser->get('/api/v1/companies/current'), 'getCurrentCompany', 401);
});
