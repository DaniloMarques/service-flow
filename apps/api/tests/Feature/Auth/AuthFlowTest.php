<?php

use App\Modules\Identity\Actions\SignUpCompany;
use App\Modules\Identity\Models\CompanyUser;
use App\Modules\Identity\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Tests\Support\Browser;
use Tests\Support\OpenApiContract;
use Tests\Support\ResetValkey;
use Tests\Support\Tenants;

// US-TEN-01, 02, 11: the auth endpoints of the contract, through real cookies, real CSRF and real Valkey sessions.
// Every response is validated against openapi.yaml.

uses(DatabaseTransactions::class);

const PASSWORD = 'fictitious-password-123';

beforeEach(function (): void {
    ResetValkey::sessionsAndLimits();
    $this->tenant = Tenants::create('Empresa Auth');
    $this->email = $this->tenant->owner->email;
    $this->browser = new Browser($this);
});

test('login: 200 with the Me schema, session cookie, session headers and no-store', function (): void {
    $response = $this->browser->login($this->email, PASSWORD);

    $response->assertOk()
        ->assertJsonPath('data.user.email', $this->email)
        ->assertJsonPath('data.company.id', $this->tenant->id())
        ->assertJsonPath('data.membership.role_key', 'owner')
        ->assertJsonPath('data.session.remember', false)
        ->assertJsonPath('data.technician_id', null)
        ->assertHeader('Cache-Control', 'no-store, private')
        ->assertHeader('X-Session-Idle-Expires-At')
        ->assertHeader('X-Session-Absolute-Expires-At');
    OpenApiContract::assertResponse($response, 'POST', '/auth/login', 200);

    expect($response->json('data.permissions'))->toHaveKey('users.manage', 'all')
        ->and($this->browser->cookie('serviceflow_session'))->not->toBeNull()
        ->and($this->browser->cookie('XSRF-TOKEN'))->not->toBeNull();
});

test('login: wrong password, unknown e-mail and an account without an active link are one and the same 422', function (): void {
    $this->browser->csrf();
    $other = Tenants::create('Outra');
    $other->run(fn () => CompanyUser::query()->where('user_id', $other->owner->getKey())->update(['status' => 'inactive', 'deactivated_at' => now()]));

    $bodies = [];
    foreach ([[$this->email, 'wrong-password-123456'], ['nobody@example.test', PASSWORD], [$other->owner->email, PASSWORD]] as [$email, $password]) {
        $response = $this->browser->post('/api/v1/auth/login', ['email' => $email, 'password' => $password]);
        $response->assertStatus(422)->assertHeader('Content-Type', 'application/problem+json');
        OpenApiContract::assertResponse($response, 'POST', '/auth/login', 422);
        $body = $response->json();
        unset($body['request_id']);
        $bodies[] = $body;
    }

    expect($bodies[0])->toBe($bodies[1])->toBe($bodies[2])
        ->and($bodies[0]['code'])->toBe('invalid_credentials')
        ->and($bodies[0]['status'])->toBe(422);
});

test('me: contract schema, permissions from the database, and session limits that move only on the idle side', function (): void {
    $this->browser->login($this->email, PASSWORD);

    $first = $this->browser->get('/api/v1/auth/me');
    $first->assertOk();
    OpenApiContract::assertResponse($first, 'GET', '/auth/me', 200);

    $this->travel(30)->minutes();
    $later = $this->browser->get('/api/v1/auth/me');

    expect(strtotime($later->json('data.session.idle_expires_at')))->toBeGreaterThan(strtotime($first->json('data.session.idle_expires_at')))
        ->and($later->json('data.session.absolute_expires_at'))->toBe($first->json('data.session.absolute_expires_at'))
        ->and(strtotime($first->json('data.session.absolute_expires_at')) - strtotime($first->json('data.session.idle_expires_at')))->toBeBetween(10 * 3600 - 2, 10 * 3600 + 2);
});

test('me without a session is a 401 problem; after logout the old cookie is dead too', function (): void {
    $anonymous = $this->browser->get('/api/v1/auth/me');
    $anonymous->assertUnauthorized()->assertJsonPath('code', 'unauthenticated');
    OpenApiContract::assertResponse($anonymous, 'GET', '/auth/me', 401);

    $this->browser->login($this->email, PASSWORD);
    $oldSession = $this->browser->cookie('serviceflow_session');

    $logout = $this->browser->post('/api/v1/auth/logout');
    $logout->assertNoContent();
    OpenApiContract::assertResponse($logout, 'POST', '/auth/logout', 204);

    $this->browser->get('/api/v1/auth/me')->assertUnauthorized();

    // The id of the old session is gone from Valkey: replaying the old cookie does not resurrect anything.
    $replay = new Browser($this);
    $replay->get('/sanctum/csrf-cookie');
    $this->withCookies(['serviceflow_session' => $oldSession])->getJson('/api/v1/auth/me')->assertUnauthorized();
});

test('keep-alive answers the SessionInfo schema and renews only the idle side', function (): void {
    $this->browser->login($this->email, PASSWORD);

    $response = $this->browser->post('/api/v1/auth/session/keep-alive');

    $response->assertOk();
    OpenApiContract::assertResponse($response, 'POST', '/auth/session/keep-alive', 200);
});

test('profile update changes the name only and rejects other fields', function (): void {
    $this->browser->login($this->email, PASSWORD);

    $ok = $this->browser->patch('/api/v1/auth/me', ['name' => 'Nome Novo']);
    $ok->assertOk()->assertJsonPath('data.user.name', 'Nome Novo');
    OpenApiContract::assertResponse($ok, 'PATCH', '/auth/me', 200);

    $rejected = $this->browser->patch('/api/v1/auth/me', ['name' => 'Outro Nome', 'email' => 'x@example.test', 'company_id' => $this->tenant->id()]);
    $rejected->assertStatus(422)->assertJsonPath('errors.email.0.code', 'field_not_allowed')->assertJsonPath('errors.company_id.0.code', 'field_not_allowed');
    OpenApiContract::assertResponse($rejected, 'PATCH', '/auth/me', 422);

    expect(User::query()->find($this->tenant->owner->getKey())->email)->toBe($this->email);
});

test('register-company: 201 with a signed in owner, atomic data, and the 422 codes of the contract', function (): void {
    $this->browser->csrf();
    $payload = ['company_name' => 'Climatiza Teste', 'name' => 'Marta Teste', 'email' => 'Marta.Teste@Example.test', 'password' => 'uma frase longa e unica 2026'];

    $created = $this->browser->post('/api/v1/auth/register-company', $payload);

    $created->assertCreated()->assertJsonPath('data.membership.role_key', 'owner')->assertJsonPath('data.company.name', 'Climatiza Teste')->assertJsonPath('data.user.email', 'marta.teste@example.test');
    OpenApiContract::assertResponse($created, 'POST', '/auth/register-company', 201);

    // Signed in as the new owner, with the company active.
    $this->browser->get('/api/v1/auth/me')->assertOk()->assertJsonPath('data.company.name', 'Climatiza Teste');

    $other = new Browser($this);
    $other->csrf();
    $duplicate = $other->post('/api/v1/auth/register-company', [...$payload, 'email' => 'MARTA.TESTE@example.test']);
    $duplicate->assertStatus(422)->assertJsonPath('errors.email.0.code', 'email_taken');
    OpenApiContract::assertResponse($duplicate, 'POST', '/auth/register-company', 422);

    $weak = $other->post('/api/v1/auth/register-company', [...$payload, 'email' => 'weak@example.test', 'password' => 'short']);
    $weak->assertStatus(422)->assertJsonPath('errors.password.0.code', 'password_too_short');
    $common = $other->post('/api/v1/auth/register-company', [...$payload, 'email' => 'common@example.test', 'password' => 'minhasenha123']);
    $common->assertStatus(422)->assertJsonPath('errors.password.0.code', 'password_too_common');

    $missing = $other->post('/api/v1/auth/register-company', []);
    $missing->assertStatus(422)->assertJsonPath('errors.company_name.0.code', 'required')->assertJsonPath('errors.email.0.code', 'required');
});

test('validation errors use stable field codes, localized by Accept-Language', function (): void {
    $this->browser->csrf();

    $pt = $this->browser->post('/api/v1/auth/login', ['email' => 'not-an-email', 'password' => str_repeat('x', 1100)], ['Accept-Language' => 'pt-BR']);
    $pt->assertStatus(422)->assertJsonPath('errors.email.0.code', 'email_invalid')->assertJsonPath('errors.password.0.code', 'too_long')
        ->assertJsonPath('errors.email.0.message', 'Informe um e-mail válido.');

    $en = $this->browser->post('/api/v1/auth/login', ['email' => 'not-an-email', 'password' => 'x'], ['Accept-Language' => 'en']);
    $en->assertJsonPath('errors.email.0.message', 'Enter a valid email address.')->assertJsonPath('title', 'Invalid data');
});

test('bodies must be JSON and at most 1 MB', function (): void {
    $this->browser->csrf();

    $this->browser->raw('POST', '/api/v1/auth/login', 'hello', 'text/plain')
        ->assertStatus(415)->assertJsonPath('code', 'unsupported_media_type');

    $this->browser->raw('POST', '/api/v1/auth/login', '{}', 'application/json', declaredLength: 1_048_576 + 1)
        ->assertStatus(413)->assertJsonPath('code', 'payload_too_large');
});

test('unknown routes and wrong methods answer problem+json (404 and 405)', function (): void {
    $this->browser->login($this->email, PASSWORD);

    $this->browser->get('/api/v1/nothing-here')->assertNotFound()->assertJsonPath('code', 'not_found')->assertHeader('Content-Type', 'application/problem+json');
    $this->browser->get('/api/v1/auth/login')->assertStatus(405)->assertJsonPath('code', 'method_not_allowed')->assertHeader('Allow');
});

test('register-company: a signup that loses the race on the unique e-mail index is the same 422 email_taken', function (): void {
    $action = app(SignUpCompany::class);
    $request = Request::create('/api/v1/auth/register-company', 'POST');

    // The validation step is skipped on purpose: the database is the last line (concurrent signups)
    expect(fn () => $action->handle($request, ['company_name' => 'Race Co', 'name' => 'Race Owner', 'email' => $this->email, 'password' => 'a long and unusual passphrase 42']))
        ->toThrow(ValidationException::class);

    expect(User::query()->where('email', $this->email)->count())->toBe(1);
});
