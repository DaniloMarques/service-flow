<?php

use App\Modules\Identity\Jobs\SendPasswordResetMail;
use App\Modules\Identity\Mail\PasswordResetMail;
use App\Modules\Identity\Models\Role;
use App\Modules\Tenancy\Exceptions\NoTenantContext;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Browser;
use Tests\Support\OpenApiContract;
use Tests\Support\ResetValkey;
use Tests\Support\Tenants;

// FLW-02, BR-USR-07/08, BR-SEC-12: forgot, mail, reset with a 1 h single use token, all sessions ended.

uses(DatabaseTransactions::class);

beforeEach(function (): void {
    ResetValkey::sessionsAndLimits();
    $this->tenant = Tenants::create('Empresa Reset');
    $this->email = $this->tenant->owner->email;
    $this->browser = new Browser($this);
    $this->browser->csrf();
});

/** Runs the queued job like a worker and returns [token, email] from the link of the e-mail. */
function deliverResetMail(object $test): array
{
    Queue::fake();
    Mail::fake();
    $test->browser->post('/api/v1/auth/forgot-password', ['email' => $test->email])->assertStatus(202);

    $job = Queue::pushed(SendPasswordResetMail::class)->first();
    $job->handle();

    $mail = Mail::sent(PasswordResetMail::class)->first();
    expect($mail->hasTo($test->email))->toBeTrue();
    preg_match('#/reset-password/([^?]+)\?email=(.+)$#', $mail->link, $parts);

    return [$parts[1], rawurldecode($parts[2]), $mail];
}

test('the link of the e-mail carries token and e-mail, lives 60 minutes, and the table stores only a hash', function (): void {
    [$token, $email, $mail] = deliverResetMail($this);

    expect($email)->toBe($this->email)
        ->and($mail->minutes)->toBe(60)
        ->and(config('auth.passwords.users.expire'))->toBe(60)
        ->and(strlen($token))->toBeGreaterThanOrEqual(40);

    $stored = DB::table('password_reset_tokens')->where('email', $this->email)->value('token');
    expect($stored)->not->toBe($token)->and($stored)->not->toContain($token);
});

test('reset: a valid token changes the password, is single use, and ends every session and device', function (): void {
    $other = new Browser($this);
    $other->login($this->email, 'fictitious-password-123', remember: true)->assertOk();
    [$token] = deliverResetMail($this);
    $password = 'a long and unusual passphrase 42';

    $response = $this->browser->post('/api/v1/auth/reset-password', ['token' => $token, 'email' => $this->email, 'password' => $password]);
    $response->assertNoContent();
    OpenApiContract::assertResponse($response, 'POST', '/auth/reset-password', 204);

    // no session was opened by the reset itself
    $this->browser->get('/api/v1/auth/me')->assertUnauthorized();
    // the other session and the remembered device are gone
    $other->get('/api/v1/auth/me')->assertUnauthorized()->assertJsonPath('code', 'session_revoked');
    $other->idleTimePasses();
    $other->get('/api/v1/auth/me')->assertUnauthorized();
    // old password dead, new one works, the token cannot be reused
    (new Browser($this))->login($this->email, 'fictitious-password-123')->assertStatus(422);
    (new Browser($this))->login($this->email, $password)->assertOk();
    $this->browser->post('/api/v1/auth/reset-password', ['token' => $token, 'email' => $this->email, 'password' => 'yet another unusual passphrase 44'])
        ->assertStatus(422)->assertJsonPath('code', 'reset_token_invalid');
});

test('a token older than 60 minutes is refused', function (): void {
    [$token] = deliverResetMail($this);

    $this->travel(59)->minutes();
    // still valid at 59 minutes: do not consume it, just check that the 61 minute mark fails
    $this->travel(2)->minutes();

    $response = $this->browser->post('/api/v1/auth/reset-password', ['token' => $token, 'email' => $this->email, 'password' => 'a long and unusual passphrase 42']);
    $response->assertStatus(422)->assertJsonPath('code', 'reset_token_invalid');
    OpenApiContract::assertResponse($response, 'POST', '/auth/reset-password', 422);
    $this->travelBack();
});

test('the reset job is a no tenant job: it runs with an empty database context and touches no tenant table', function (): void {
    Mail::fake();
    $this->tenant->run(fn () => null);

    $before = DB::selectOne("select current_setting('app.company_id', true) as c, current_setting('app.user_id', true) as u");
    (new SendPasswordResetMail((string) $this->tenant->owner->getKey()))->handle();
    $after = DB::selectOne("select current_setting('app.company_id', true) as c, current_setting('app.user_id', true) as u");

    expect(($before->c ?? '').($before->u ?? ''))->toBe('')->and(($after->c ?? '').($after->u ?? ''))->toBe('');
    Mail::assertSent(PasswordResetMail::class, 1);
});

test('ISO-79: the no-tenant job runs with an empty database context, where tenant tables show nothing, and still works', function (): void {
    Mail::fake();

    // Sanity: inside a tenant the roles are visible; with the empty context (what a worker has for this job) they are not
    expect($this->tenant->run(fn () => Role::query()->count()))->toBe(5);
    expect(fn () => Role::query()->count())->toThrow(NoTenantContext::class)
        ->and(DB::table('roles')->count())->toBe(0);

    (new SendPasswordResetMail((string) $this->tenant->owner->getKey()))->handle();

    Mail::assertSent(PasswordResetMail::class, 1);
    expect(DB::selectOne("select nullif(current_setting('app.company_id', true), '') as c")->c)->toBeNull()
        ->and(DB::table('password_reset_tokens')->where('email', $this->email)->exists())->toBeTrue();
});
