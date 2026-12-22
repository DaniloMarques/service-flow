<?php

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Models\CompanyUser;
use App\Modules\Identity\Models\Invitation;
use App\Modules\Identity\Models\User;
use App\Modules\Notifications\Jobs\SendInvitationEmail;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Tests\Support\Browser;
use Tests\Support\OpenApiContract;
use Tests\Support\ResetValkey;
use Tests\Support\SignedIn;
use Tests\Support\Tenants;

// US-TEN-07 (AC-TEN-07-01..04), US-SEC-09 (the invitation link is public and rate limited), BR-USR-11 (the conflict is told
// only to the owner of the e-mail). The link is exercised through the real routes; the token comes from the queued job,
// the only place where it exists besides the e-mail.

uses(DatabaseTransactions::class);

const NEW_PASSWORD = 'uma frase longa e unica para a Ana 2026';

beforeEach(function (): void {
    ResetValkey::sessionsAndLimits();
    Queue::fake();
    $this->a = Tenants::create('Empresa A');
    $this->b = Tenants::create('Empresa B');
    $this->owner = SignedIn::as($this, $this->a, 'owner');
    $this->guest = new Browser($this);
});

/** Invites and returns the token in the clear. */
function inviteToken(Browser $owner, string $email, string $role = 'technician'): string
{
    $owner->post('/api/v1/invitations', ['email' => $email, 'role_key' => $role])->assertCreated();

    return Queue::pushed(SendInvitationEmail::class)->last()->email->token;
}

function accept(Browser $guest, string $token, array $body)
{
    $guest->csrf();

    return $guest->post("/api/v1/invitations/$token/accept", $body);
}

test('the preview shows what the screen needs and nothing more: company, role, masked e-mail, whether the account exists', function (): void {
    $token = inviteToken($this->owner, 'jonas.novo@example.test', 'dispatcher');

    $response = $this->guest->get("/api/v1/invitations/$token");

    $response->assertOk()->assertExactJson(['data' => [
        'company_name' => 'Empresa A', 'role_key' => 'dispatcher', 'email_masked' => 'j***@example.test', 'account_exists' => false,
        'expires_at' => $response->json('data.expires_at'),
    ]]);
    OpenApiContract::assertOperation($response, 'getInvitationByToken');

    // an e-mail that already has an account (anywhere) shows the other layout, to whoever holds the token
    $existing = $this->b->addMember('technician');
    $other = inviteToken($this->owner, $existing->email);
    $this->guest->get("/api/v1/invitations/$other")->assertOk()->assertJsonPath('data.account_exists', true);
});

test('AC-TEN-07-02: a token that is malformed, unknown, altered, expired, used, replaced or revoked is always the same 410', function (): void {
    $old = inviteToken($this->owner, 'a@example.test');
    $this->owner->post('/api/v1/invitations', ['email' => 'a@example.test', 'role_key' => 'technician'])->assertCreated();
    $current = Queue::pushed(SendInvitationEmail::class)->last()->email->token;

    $expired = inviteToken($this->owner, 'b@example.test');
    $this->a->run(fn () => Invitation::query()->where('email', 'b@example.test')->update(['expires_at' => now()->subSecond()]));

    $used = inviteToken($this->owner, 'c@example.test');
    accept($this->guest, $used, ['name' => 'Cris Usada', 'password' => NEW_PASSWORD])->assertOk();

    $revoked = inviteToken($this->owner, 'd@example.test');
    $id = $this->a->run(fn () => Invitation::query()->where('email', 'd@example.test')->value('id'));
    $this->owner->post("/api/v1/invitations/$id/revoke")->assertNoContent();

    $altered = substr($current, 0, -1).($current[-1] === 'A' ? 'B' : 'A');
    $bodies = [];
    foreach (['malformed' => 'not-a-token', 'short' => 'abc', 'unknown' => str_repeat('A', 43), 'altered' => $altered, 'replaced' => $old, 'expired' => $expired, 'used' => $used, 'revoked' => $revoked] as $state => $token) {
        Redis::connection('limiter')->flushdb(); // the 10 per minute of the IP is not what is under test here
        $guest = new Browser($this);
        $preview = $guest->get("/api/v1/invitations/$token");
        $attempt = accept($guest, $token, ['name' => 'Intruso Teste', 'password' => NEW_PASSWORD]);

        $preview->assertStatus(410)->assertJsonPath('code', 'invitation_invalid');
        $attempt->assertStatus(410)->assertJsonPath('code', 'invitation_invalid');
        OpenApiContract::assertOperation($preview, 'getInvitationByToken', 410);
        OpenApiContract::assertOperation($attempt, 'acceptInvitation', 410);
        $body = $preview->json();
        unset($body['request_id'], $body['instance']);
        $bodies[$state] = $body;
    }

    expect(array_unique(array_map('json_encode', $bodies)))->toHaveCount(1);
    // none of them created a link: the owner, the one accepted ("used") and nobody else
    expect($this->a->run(fn () => CompanyUser::query()->count()))->toBe(2)->and(User::query()->where('email', 'a@example.test')->exists())->toBeFalse();
});

test('AC-TEN-07-01: a new account sets name and password, gets the role of the invitation, a session in the company, and the token is consumed', function (): void {
    $token = inviteToken($this->owner, 'novo.tec@example.test', 'technician');

    $response = accept($this->guest, $token, ['name' => 'Novo Técnico', 'password' => NEW_PASSWORD]);

    $response->assertOk()->assertJsonPath('data.user.email', 'novo.tec@example.test')->assertJsonPath('data.user.name', 'Novo Técnico')
        ->assertJsonPath('data.company.id', $this->a->id())->assertJsonPath('data.membership.role_key', 'technician')
        ->assertJsonPath('data.membership.status', 'active')->assertHeader('X-Session-Idle-Expires-At');
    OpenApiContract::assertOperation($response, 'acceptInvitation');

    // The session works: the account is a technician of A (no users.view)
    $this->guest->get('/api/v1/auth/me')->assertOk()->assertJsonPath('data.company.name', 'Empresa A');
    $this->guest->get('/api/v1/users')->assertForbidden();

    $user = User::query()->where('email', 'novo.tec@example.test')->sole();
    expect($user->email_verified_at)->not->toBeNull()->and(Hash::check(NEW_PASSWORD, $user->password))->toBeTrue();
    $this->a->run(function () use ($user): void {
        $link = CompanyUser::query()->where('user_id', $user->getKey())->sole();
        $invitation = Invitation::query()->sole();
        expect($link->role_key)->toBe('technician')->and($link->status)->toBe('active')->and($link->invited_by)->toBe($this->a->owner->getKey())
            ->and($invitation->accepted_at)->not->toBeNull()->and($invitation->accepted_user_id)->toBe($user->getKey());

        $event = AuditLog::query()->where('event_type', 'invitation.accepted')->sole();
        expect($event->actor_user_id)->toBe($user->getKey())->and($event->entity_id)->toBe($invitation->getKey())->and($event->changes['role_key'])->toEqual(['old' => null, 'new' => 'technician']);
    });

    // consumed: the same link does not work again, and the owner sees it accepted with no delivery state
    accept(new Browser($this), $token, ['name' => 'Outra Pessoa', 'password' => NEW_PASSWORD])->assertStatus(410);
    $list = $this->owner->get('/api/v1/invitations')->json('data.0');
    expect($list['status'])->toBe('accepted')->and($list['delivery_status'])->toBeNull()->and($list['accepted_at'])->not->toBeNull();
});

test('a new account needs a name and a password that follows the policy (422), and role and company are not fields', function (): void {
    $token = inviteToken($this->owner, 'senha.fraca@example.test');

    $noName = accept($this->guest, $token, ['password' => NEW_PASSWORD]);
    $noName->assertStatus(422)->assertJsonPath('errors.name.0.code', 'required');
    OpenApiContract::assertOperation($noName, 'acceptInvitation', 422);
    accept($this->guest, $token, ['name' => 'Fraca Senha', 'password' => 'curta'])->assertStatus(422)->assertJsonPath('errors.password.0.code', 'password_too_short');
    accept($this->guest, $token, ['name' => 'Fraca Senha', 'password' => 'password1234'])->assertStatus(422)->assertJsonPath('errors.password.0.code', 'password_too_common');
    accept($this->guest, $token, ['name' => 'Fraca Senha', 'password' => NEW_PASSWORD, 'role_key' => 'administrator', 'company_id' => $this->b->id()])
        ->assertStatus(422)->assertJsonPath('errors.role_key.0.code', 'field_not_allowed')->assertJsonPath('errors.company_id.0.code', 'field_not_allowed');

    // nothing was consumed by the failures: the right answer still works
    accept($this->guest, $token, ['name' => 'Fraca Senha', 'password' => NEW_PASSWORD])->assertOk()->assertJsonPath('data.membership.role_key', 'technician');
});

test('AC-TEN-07-04: an account with no active link accepts with its current password, which is not changed, and keeps its name', function (): void {
    $person = User::factory()->create(['name' => 'Pessoa Antiga']);
    $hash = $person->password;
    $token = inviteToken($this->owner, $person->email, 'dispatcher');

    $wrong = accept($this->guest, $token, ['password' => 'a senha errada de novo 123']);
    $wrong->assertStatus(422)->assertJsonPath('code', 'invalid_credentials')->assertJsonPath('errors.password.0.code', 'current_password_invalid');
    OpenApiContract::assertOperation($wrong, 'acceptInvitation', 422);
    expect($this->a->run(fn () => CompanyUser::query()->where('user_id', $person->getKey())->count()))->toBe(0);

    $ok = accept($this->guest, $token, ['name' => 'Nome Ignorado', 'password' => SignedIn::MEMBER_PASSWORD]);

    $ok->assertOk()->assertJsonPath('data.user.name', 'Pessoa Antiga')->assertJsonPath('data.membership.role_key', 'dispatcher')->assertJsonPath('data.company.id', $this->a->id());
    expect(User::query()->find($person->getKey())->password)->toBe($hash);
});

test('AC-TEN-07-03: an account that is active in another company is refused only after it proves the password, and the inviter sees nothing', function (): void {
    $dispatcherOfB = $this->b->addMember('dispatcher');
    $token = inviteToken($this->owner, $dispatcherOfB->email, 'dispatcher');

    // Without the password nothing is told: the same 422 as any wrong password
    $stranger = accept(new Browser($this), $token, ['password' => 'quem nao e o dono do email 1']);
    $stranger->assertStatus(422)->assertJsonPath('code', 'invalid_credentials');

    $owner = accept($this->guest, $token, ['password' => SignedIn::MEMBER_PASSWORD]);
    $owner->assertStatus(409)->assertJsonPath('code', 'invitation_account_conflict');
    OpenApiContract::assertOperation($owner, 'acceptInvitation', 409);

    // No link, still pending, and the inviter's list is the one of any pending invitation
    expect($this->a->run(fn () => CompanyUser::query()->where('user_id', $dispatcherOfB->getKey())->count()))->toBe(0);
    $row = $this->owner->get('/api/v1/invitations')->json('data.0');
    expect($row['status'])->toBe('pending')->and($row['accepted_at'])->toBeNull()->and(json_encode($row))->not->toContain('conflict');
    // and the session of the person was not opened for A
    $this->guest->get('/api/v1/auth/me')->assertUnauthorized();
});

test('the password of an existing account is guessed under the lock of the login: after the failures even the right one answers 429', function (): void {
    config(['serviceflow.rate_limits.login_failures_before_delay' => 2]);
    $person = User::factory()->create();
    $token = inviteToken($this->owner, $person->email);

    foreach (['errada numero um 123', 'errada numero dois 123'] as $wrong) {
        accept($this->guest, $token, ['password' => $wrong])->assertStatus(422);
    }
    $locked = accept($this->guest, $token, ['password' => SignedIn::MEMBER_PASSWORD]);

    $locked->assertStatus(429)->assertJsonPath('code', 'rate_limited')->assertHeader('Retry-After');
    OpenApiContract::assertOperation($locked, 'acceptInvitation', 429);
    expect($this->a->run(fn () => CompanyUser::query()->where('user_id', $person->getKey())->count()))->toBe(0);
});

test('a former member of the same company who was deactivated returns with the role of the new invitation', function (): void {
    $former = $this->a->addMember('technician');
    $this->owner->post('/api/v1/users/'.$former->getKey().'/deactivate')->assertOk();
    $token = inviteToken($this->owner, $former->email, 'dispatcher');

    accept($this->guest, $token, ['password' => SignedIn::MEMBER_PASSWORD])->assertOk()->assertJsonPath('data.membership.role_key', 'dispatcher');

    $this->a->run(function () use ($former): void {
        $link = CompanyUser::query()->where('user_id', $former->getKey())->sole();
        expect($link->status)->toBe('active')->and($link->role_key)->toBe('dispatcher')->and($link->deactivated_at)->toBeNull();
    });
});

test('a token only ever opens the company that issued it', function (): void {
    $token = inviteToken($this->owner, 'so.na.a@example.test', 'administrator');

    $response = accept($this->guest, $token, ['name' => 'So Na A', 'password' => NEW_PASSWORD]);

    $response->assertOk()->assertJsonPath('data.company.id', $this->a->id())->assertJsonPath('data.membership.role_key', 'administrator');
    expect($this->b->run(fn () => CompanyUser::query()->count()))->toBe(1);
    $this->guest->get('/api/v1/auth/me')->assertJsonPath('data.memberships.0.company_id', $this->a->id());
});

test('BR-SEC-02: 10 requests per minute per IP on the two public routes of the link, 429 after that, and the accept needs the CSRF token', function (): void {
    $token = inviteToken($this->owner, 'limite@example.test');

    $csrf = new Browser($this);
    $csrf->csrf();
    $csrf->withoutHeader('Origin');
    $csrf->post("/api/v1/invitations/$token/accept", ['name' => 'Sem Csrf', 'password' => NEW_PASSWORD], ['X-XSRF-TOKEN' => 'forged'])->assertStatus(419);

    ResetValkey::sessionsAndLimits();
    $guest = new Browser($this);
    for ($i = 0; $i < 10; $i++) {
        $guest->get('/api/v1/invitations/'.str_repeat('B', 43))->assertStatus(410);
    }
    $limited = $guest->get('/api/v1/invitations/'.str_repeat('B', 43));

    $limited->assertStatus(429)->assertJsonPath('code', 'rate_limited');
    OpenApiContract::assertOperation($limited, 'getInvitationByToken', 429);
    // the accept shares the limit of the IP: it is refused before it looks at the token
    accept($guest, $token, ['name' => 'Limitado Teste', 'password' => NEW_PASSWORD])->assertStatus(429);
});

test('no token, e-mail or password of an invitation reaches the logs, in any step of the flow', function (): void {
    $stream = tempnam(sys_get_temp_dir(), 'sf-invite-log-');
    config(['logging.default' => 'json', 'logging.channels.json.handler_with.stream' => $stream]);

    $email = 'sigilo.total@example.test';
    $token = inviteToken($this->owner, $email, 'technician');
    $this->guest->get("/api/v1/invitations/$token");
    accept($this->guest, $token, ['name' => 'Sigilo Total', 'password' => 'a wrong password for the log 1'])->assertOk();
    accept(new Browser($this), $token, ['name' => 'Segunda Vez', 'password' => NEW_PASSWORD])->assertStatus(410);

    $logs = (string) file_get_contents($stream);
    @unlink($stream);

    expect($logs)->not->toBe('')->not->toContain($token)->not->toContain($email)->not->toContain(hash('sha256', $token))
        ->not->toContain('a wrong password for the log 1')->not->toContain(NEW_PASSWORD)
        ->toContain('auth.invitation.accepted');
});
