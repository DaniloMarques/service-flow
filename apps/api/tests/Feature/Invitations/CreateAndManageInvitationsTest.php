<?php

use App\Modules\Audit\Models\AuditLog;
use App\Modules\Identity\Models\CompanyUser;
use App\Modules\Identity\Models\Invitation;
use App\Modules\Notifications\Jobs\SendInvitationEmail;
use App\Modules\Notifications\Models\Notification;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\Support\Browser;
use Tests\Support\OpenApiContract;
use Tests\Support\ResetValkey;
use Tests\Support\SignedIn;
use Tests\Support\Tenants;

// US-TEN-06 (AC-TEN-06-01..05), US-TEN-08 (AC-TEN-08-01) and the outbox side of US-NOT-01 (AC-NOT-01-01): creating, listing,
// resending and revoking invitations. Accepting them is AcceptInvitationTest; the e-mail job is InvitationEmailJobTest.

uses(DatabaseTransactions::class);

beforeEach(function (): void {
    ResetValkey::sessionsAndLimits();
    Queue::fake();
    $this->a = Tenants::create('Empresa A');
    $this->b = Tenants::create('Empresa B');
    $this->owner = SignedIn::as($this, $this->a, 'owner');
});

/** The token in the clear of the latest message queued (the only place it exists besides the e-mail). */
function queuedToken(): string
{
    return Queue::pushed(SendInvitationEmail::class)->last()->email->token;
}

function invite(Browser $browser, string $email, string $role = 'technician')
{
    return $browser->post('/api/v1/invitations', ['email' => $email, 'role_key' => $role]);
}

test('AC-TEN-06-01 and AC-NOT-01-01: the invitation lasts 7 days, only the hash of the token is stored, and the e-mail is a queued outbox row', function (): void {
    $response = invite($this->owner, 'Novo.Tec@Exemplo.test');

    $response->assertCreated()->assertHeader('Location')
        ->assertJsonPath('data.email', 'novo.tec@exemplo.test')->assertJsonPath('data.role_key', 'technician')
        ->assertJsonPath('data.status', 'pending')->assertJsonPath('data.delivery_status', 'queued')->assertJsonPath('data.accepted_at', null)
        ->assertJsonPath('data.created_by.id', (string) $this->a->owner->getKey());
    OpenApiContract::assertOperation($response, 'createInvitation');

    $token = queuedToken();
    expect($token)->toHaveLength(43)->and(json_encode($response->json()))->not->toContain($token);

    $this->a->run(function () use ($token, $response): void {
        $row = Invitation::query()->sole();
        expect($row->token_hash)->toBe(hash('sha256', $token))->toHaveLength(64)
            ->and($row->getAttributes())->not->toContain($token)
            ->and(abs($row->expires_at->diffInSeconds(now()->addDays(7))))->toBeLessThan(5)
            ->and($row->created_by)->toBe($this->a->owner->getKey())
            ->and($response->json('data.id'))->toBe($row->getKey());

        // The outbox row is in the transaction of the invitation: queued, one try none, no token in it
        $message = Notification::query()->sole();
        expect($message->status->value)->toBe('queued')->and($message->type)->toBe('user_invitation')->and($message->subject_id)->toBe($row->getKey())
            ->and($message->recipient_email)->toBe('novo.tec@exemplo.test')->and($message->attempts)->toBe(0)
            ->and(json_encode($message->getAttributes()))->not->toContain($token);

        $event = AuditLog::query()->where('event_type', 'invitation.created')->sole();
        expect($event->entity_id)->toBe($row->getKey())->and($event->changes['role_key'])->toEqual(['old' => null, 'new' => 'technician'])
            ->and($event->changes['email'])->toEqual(['changed' => true])
            ->and(json_encode($event->getAttributes()))->not->toContain($token);
    });

    Queue::assertPushed(SendInvitationEmail::class, 1);
});

test('AC-TEN-06-02: which roles each role may invite', function (string $who, string $role, int $status): void {
    $browser = SignedIn::as($this, $this->a, $who);

    $response = invite($browser, 'pessoa.'.Str::lower(Str::random(6)).'@example.test', $role);

    $response->assertStatus($status);
    if ($status === 403) {
        OpenApiContract::assertOperation($response, 'createInvitation', 403);
        if (in_array($who, ['administrator', 'owner'], true)) {
            $response->assertJsonPath('code', 'invitation_role_not_allowed');
        }
        expect($this->a->run(fn () => Invitation::query()->count()))->toBe(0);
    }
    if ($status === 422) {
        $response->assertJsonPath('errors.role_key.0.code', 'invalid_choice');
    }
})->with([
    ['owner', 'administrator', 201], ['owner', 'dispatcher', 201], ['owner', 'technician', 201],
    ['administrator', 'dispatcher', 201], ['administrator', 'technician', 201], ['administrator', 'administrator', 403],
    ['owner', 'owner', 422], ['administrator', 'customer', 422], ['dispatcher', 'technician', 403], ['technician', 'technician', 403],
]);

test('AC-TEN-06-03: the answer is the same for a new e-mail and for an e-mail that has an account in another company', function (): void {
    $dispatcherOfB = $this->b->addMember('dispatcher');

    $existing = invite($this->owner, $dispatcherOfB->email, 'dispatcher');
    $unknown = invite($this->owner, 'pessoa.nova@example.test', 'dispatcher');

    $existing->assertCreated();
    $unknown->assertCreated();
    OpenApiContract::assertOperation($existing, 'createInvitation');

    // Same status, same shape and same values for everything that is not the person: no hint of the account of B
    $strip = fn (array $body): array => array_diff_key($body['data'], array_flip(['id', 'email', 'expires_at', 'last_sent_at', 'created_at']));
    expect($strip($existing->json()))->toBe($strip($unknown->json()))
        ->and(array_keys($existing->json('data')))->toBe(array_keys($unknown->json('data')))
        ->and($existing->headers->get('Location'))->toBe($unknown->headers->get('Location'));

    // Both are pending for the owner of A, and B never sees them
    $list = $this->owner->get('/api/v1/invitations');
    expect(collect($list->json('data'))->pluck('status')->all())->toBe(['pending', 'pending']);
    $this->b->run(fn () => expect(Invitation::query()->count())->toBe(0));
    // and the account of B has no link to A
    $this->a->run(fn () => expect(CompanyUser::query()->where('user_id', $dispatcherOfB->getKey())->count())->toBe(0));
});

test('AC-TEN-06-05: an active member of the own company is a 409 and creates nothing; a deactivated one can be invited again', function (): void {
    $dispatcher = $this->a->addMember('dispatcher');

    $conflict = invite($this->owner, strtoupper($dispatcher->email), 'technician');
    $conflict->assertStatus(409)->assertJsonPath('code', 'user_already_member');
    OpenApiContract::assertOperation($conflict, 'createInvitation', 409);
    expect($this->a->run(fn () => Invitation::query()->count()))->toBe(0);
    Queue::assertNothingPushed();

    $this->owner->post('/api/v1/users/'.$dispatcher->getKey().'/deactivate')->assertOk();

    invite($this->owner, $dispatcher->email, 'technician')->assertCreated();
});

test('inviting an e-mail that already has a pending invitation rotates the token of the same row and ends the previous link', function (): void {
    $first = invite($this->owner, 'volta@example.test', 'dispatcher')->assertCreated();
    $firstToken = queuedToken();

    $second = invite($this->owner, 'volta@example.test', 'technician')->assertCreated();
    $secondToken = queuedToken();

    expect($second->json('data.id'))->toBe($first->json('data.id'))->and($secondToken)->not->toBe($firstToken)
        ->and($second->json('data.role_key'))->toBe('technician');
    $this->a->run(function () use ($firstToken, $secondToken): void {
        expect(Invitation::query()->count())->toBe(1)->and(Invitation::query()->sole()->token_hash)->toBe(hash('sha256', $secondToken))->not->toBe(hash('sha256', $firstToken))
            ->and(AuditLog::query()->where('event_type', 'invitation.resent')->count())->toBe(1)
            // the message of the first token had not left yet: it is cancelled, the second is the one that will go
            ->and(Notification::query()->orderBy('created_at')->orderBy('id')->pluck('status')->map->value->all())->toBe(['cancelled', 'queued']);
    });
    (new Browser($this))->get('/api/v1/invitations/'.$firstToken)->assertStatus(410);
});

test('422 for an invalid e-mail, a missing role, an unknown field, and 401 without a session', function (): void {
    invite($this->owner, 'not-an-email')->assertStatus(422)->assertJsonPath('errors.email.0.code', 'email_invalid');
    $this->owner->post('/api/v1/invitations', ['email' => 'a@example.test'])->assertStatus(422)->assertJsonPath('errors.role_key.0.code', 'required');
    $this->owner->post('/api/v1/invitations', ['email' => 'a@example.test', 'role_key' => 'technician', 'company_id' => $this->b->id()])
        ->assertStatus(422)->assertJsonPath('errors.company_id.0.code', 'field_not_allowed');
    OpenApiContract::assertOperation(invite($this->owner, 'x'), 'createInvitation', 422);

    $anonymous = new Browser($this);
    $anonymous->csrf();
    $anonymous->post('/api/v1/invitations', ['email' => 'a@example.test', 'role_key' => 'technician'])->assertUnauthorized();
    expect($this->a->run(fn () => Invitation::query()->count()))->toBe(0);
});

test('BR-SEC-02: 50 invitations per hour per company (here 2), counted for the company and not for the user, and B is not affected', function (): void {
    config(['serviceflow.rate_limits.invitation_send_per_company_per_hour' => 2]);
    $admin = SignedIn::as($this, $this->a, 'administrator');

    invite($this->owner, 'um@example.test')->assertCreated();
    invite($admin, 'dois@example.test')->assertCreated();
    $limited = invite($this->owner, 'tres@example.test');

    $limited->assertStatus(429)->assertJsonPath('code', 'rate_limited');
    OpenApiContract::assertOperation($limited, 'createInvitation', 429);
    invite(SignedIn::as($this, $this->b, 'owner'), 'um@example.test')->assertCreated();
});

test('AC-TEN-08: the list shows the derived state and the state of the message, filters, sorts and pages', function (): void {
    invite($this->owner, 'ana@example.test', 'technician');
    invite($this->owner, 'bia@example.test', 'dispatcher');
    invite($this->owner, 'cris@example.test', 'technician');
    $this->a->run(function (): void {
        // bia: the message failed; cris: the invitation expired
        Notification::query()->where('recipient_email', 'bia@example.test')->update(['status' => 'failed']);
        Invitation::query()->where('email', 'cris@example.test')->update(['expires_at' => now()->subDay()]);
        Invitation::query()->where('email', 'ana@example.test')->update(['created_at' => now()->subHour()]);
    });

    $all = $this->owner->get('/api/v1/invitations');
    $all->assertOk()->assertJsonPath('meta.total', 3);
    OpenApiContract::assertOperation($all, 'listInvitations');
    $byEmail = collect($all->json('data'))->keyBy('email');
    expect($byEmail['ana@example.test']['status'])->toBe('pending')->and($byEmail['ana@example.test']['delivery_status'])->toBe('queued')
        ->and($byEmail['bia@example.test']['delivery_status'])->toBe('failed')
        ->and($byEmail['cris@example.test']['status'])->toBe('expired')
        // the newest first (the default is -created_at)
        ->and($all->json('data.0.email'))->not->toBe('ana@example.test')
        ->and(json_encode($all->json()))->not->toContain('token');

    expect(collect($this->owner->get('/api/v1/invitations?status=expired')->json('data'))->pluck('email')->all())->toBe(['cris@example.test'])
        ->and(collect($this->owner->get('/api/v1/invitations?status=pending&sort=email')->json('data'))->pluck('email')->all())->toBe(['ana@example.test', 'bia@example.test'])
        ->and(collect($this->owner->get('/api/v1/invitations?search=BIA')->json('data'))->pluck('email')->all())->toBe(['bia@example.test'])
        ->and($this->owner->get('/api/v1/invitations?per_page=2&page=2')->json('data'))->toHaveCount(1);

    $this->owner->get('/api/v1/invitations?status=revoked')->assertStatus(422)->assertJsonPath('errors.status.0.code', 'invalid_choice');
    $this->owner->get('/api/v1/invitations?sort=token_hash')->assertStatus(422);
    OpenApiContract::assertOperation($this->owner->get('/api/v1/invitations?sort=token_hash'), 'listInvitations', 422);
});

test('the list of A never shows an invitation of B, and the roles without users.view get 403', function (): void {
    invite($this->owner, 'so.da.a@example.test');
    invite(SignedIn::as($this, $this->b, 'owner'), 'so.da.b@example.test');

    expect(collect($this->owner->get('/api/v1/invitations')->json('data'))->pluck('email')->all())->toBe(['so.da.a@example.test']);

    foreach (['dispatcher', 'technician'] as $role) {
        $response = SignedIn::as($this, $this->a, $role)->get('/api/v1/invitations');
        $response->assertForbidden();
        OpenApiContract::assertOperation($response, 'listInvitations', 403);
    }
});

test('AC-TEN-08-01: a resend makes a new token and ends the old one, also for an expired invitation and one whose message failed', function (): void {
    $created = invite($this->owner, 'reenvio@example.test', 'dispatcher')->assertCreated();
    $id = $created->json('data.id');
    $t1 = queuedToken();

    $this->a->run(function (): void {
        Invitation::query()->update(['expires_at' => now()->subDay()]);
        Notification::query()->update(['status' => 'failed']);
    });
    $browser = new Browser($this);
    $browser->get('/api/v1/invitations/'.$t1)->assertStatus(410);

    $admin = SignedIn::as($this, $this->a, 'administrator');
    $resent = $admin->post("/api/v1/invitations/$id/resend");

    $resent->assertOk()->assertJsonPath('data.id', $id)->assertJsonPath('data.status', 'pending')->assertJsonPath('data.delivery_status', 'queued');
    OpenApiContract::assertOperation($resent, 'resendInvitation');
    $t2 = queuedToken();
    expect($t2)->not->toBe($t1);
    $browser->get('/api/v1/invitations/'.$t1)->assertStatus(410);
    $browser->get('/api/v1/invitations/'.$t2)->assertOk()->assertJsonPath('data.role_key', 'dispatcher');
    expect($this->a->run(fn () => AuditLog::query()->where('event_type', 'invitation.resent')->count()))->toBe(1);
});

test('resending or revoking an invitation of B is a 404, and an invitation to Administrator is out of reach of an Administrator (403)', function (): void {
    $foreign = invite(SignedIn::as($this, $this->b, 'owner'), 'da.b@example.test')->json('data.id');
    $adminInvite = invite($this->owner, 'novo.admin@example.test', 'administrator')->json('data.id');
    $admin = SignedIn::as($this, $this->a, 'administrator');

    foreach (['resend' => 'resendInvitation', 'revoke' => 'revokeInvitation'] as $action => $operation) {
        $notFound = $this->owner->post("/api/v1/invitations/$foreign/$action");
        $notFound->assertNotFound();
        OpenApiContract::assertOperation($notFound, $operation, 404);
        $this->owner->post("/api/v1/invitations/not-an-id/$action")->assertNotFound();

        $admin->post("/api/v1/invitations/$adminInvite/$action")->assertForbidden()->assertJsonPath('code', 'invitation_role_not_allowed');
        foreach (['dispatcher', 'technician'] as $role) {
            SignedIn::as($this, $this->a, $role)->post("/api/v1/invitations/$adminInvite/$action")->assertForbidden();
        }
    }

    expect($this->b->run(fn () => Invitation::query()->count()))->toBe(1)->and($this->a->run(fn () => Invitation::query()->count()))->toBe(1);
});

test('LAC-04: revoking deletes the pending invitation, cancels its message, records the event and kills the link', function (): void {
    $id = invite($this->owner, 'cancelado@example.test')->json('data.id');
    $token = queuedToken();

    $response = $this->owner->post("/api/v1/invitations/$id/revoke");

    $response->assertNoContent();
    OpenApiContract::assertOperation($response, 'revokeInvitation');
    $this->a->run(function () use ($id): void {
        expect(Invitation::query()->count())->toBe(0)
            ->and(Notification::query()->sole()->status->value)->toBe('cancelled')
            ->and(AuditLog::query()->where('event_type', 'invitation.revoked')->sole()->entity_id)->toBe($id);
    });
    (new Browser($this))->get('/api/v1/invitations/'.$token)->assertStatus(410)->assertJsonPath('code', 'invitation_invalid');
    $this->owner->post("/api/v1/invitations/$id/revoke")->assertNotFound();
});

test('an accepted invitation can be neither resent nor revoked (409)', function (): void {
    $id = invite($this->owner, 'aceito@example.test')->json('data.id');
    $this->a->run(fn () => Invitation::query()->update(['accepted_at' => now(), 'accepted_user_id' => $this->a->owner->getKey()]));

    $resend = $this->owner->post("/api/v1/invitations/$id/resend");
    $resend->assertStatus(409)->assertJsonPath('code', 'invitation_already_accepted');
    OpenApiContract::assertOperation($resend, 'resendInvitation', 409);
    $revoke = $this->owner->post("/api/v1/invitations/$id/revoke");
    $revoke->assertStatus(409);
    OpenApiContract::assertOperation($revoke, 'revokeInvitation', 409);
});
