<?php

use App\Modules\Identity\Models\Invitation;
use App\Modules\Notifications\Jobs\SendInvitationEmail;
use App\Modules\Notifications\Mail\InvitationMail;
use App\Modules\Notifications\Models\Notification;
use App\Modules\Notifications\Models\NotificationAttempt;
use App\Modules\Tenancy\TenantContext;
use App\Support\Queue\JobFailure;
use App\Support\Queue\QueueProfile;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Symfony\Component\Mailer\Exception\TransportException;
use Tests\Support\Browser;
use Tests\Support\FailingMailTransport;
use Tests\Support\OpenApiContract;
use Tests\Support\ResetValkey;
use Tests\Support\SignedIn;
use Tests\Support\Tenants;

// US-NOT-01 (AC-NOT-01-01..03), US-NOT-02 (AC-NOT-02-01), US-SEC-10 (a job run twice sends one e-mail) and AC-TEN-06-04 (a failed
// send does not undo the invitation). The job is run in process here, with the tenant context that its middleware would set;
// the same job in a real worker process, with its payload encrypted in Valkey, is in QueueTest.

uses(DatabaseTransactions::class);

beforeEach(function (): void {
    ResetValkey::sessionsAndLimits();
    Queue::fake();
    $this->a = Tenants::create('Climatiza Sul');
    $this->b = Tenants::create('Empresa B');
    $this->owner = SignedIn::as($this, $this->a, 'owner');
    $this->owner->post('/api/v1/invitations', ['email' => 'pessoa.convidada@example.test', 'role_key' => 'technician'])->assertCreated();
    $this->job = Queue::pushed(SendInvitationEmail::class)->last();
    $this->token = $this->job->email->token;
});

/** Runs the job as its middleware would: inside the tenant of the job. */
function runJob(SendInvitationEmail $job): void
{
    app(TenantContext::class)->run($job->companyId, fn () => $job->handle());
}

function messageOf(object $tenant): Notification
{
    return $tenant->run(fn () => Notification::query()->sole());
}

/** A mailer that refuses `$failures` times with the SMTP code and then accepts. */
function failingMailer(int $failures, int $code = 451): FailingMailTransport
{
    $transport = new FailingMailTransport($failures, $code);
    Mail::extend('failing', fn () => $transport);
    config(['mail.default' => 'failing', 'mail.mailers.failing' => ['transport' => 'failing']]);
    Mail::purge('failing');

    return $transport;
}

test('the job runs in the notifications queue with the job profile, is encrypted at rest and carries ids and the token only', function (): void {
    $job = $this->job;

    expect($job)->toBeInstanceOf(ShouldBeEncrypted::class)
        ->and($job->queue)->toBe('notifications')->and($job->tries)->toBe(5)->and($job->timeout)->toBe(30)->and($job->afterCommit)->toBeTrue()
        ->and($job->backoff())->toHaveCount(5)
        ->and($job->companyId)->toBe($this->a->id())->and($job->notificationId)->toBe((string) messageOf($this->a)->getKey())
        ->and(array_keys(get_object_vars($job)))->toContain('companyId', 'notificationId', 'email', 'requestId');

    // about 1 min, 5 min, 30 min, 2 h and 6 h, each with up to 20 % of jitter (BR-NOT-06)
    foreach ($job->backoff() as $index => $seconds) {
        $base = QueueProfile::baseBackoff('notifications')[$index];
        expect($seconds)->toBeBetween((int) floor($base * 0.8), (int) ceil($base * 1.2));
    }
});

test('AC-NOT-01-01: queued, then sending, then sent, with the time and the result of the try; the e-mail has the link, the role, the company and the validity', function (): void {
    Mail::fake();

    runJob($this->job);

    $message = messageOf($this->a);
    expect($message->status->value)->toBe('sent')->and($message->attempts)->toBe(1)->and($message->sent_at)->not->toBeNull()
        ->and($message->provider)->toBe('array')->and($message->last_error)->toBeNull();
    $this->a->run(fn () => expect(NotificationAttempt::query()->pluck('outcome')->all())->toBe(['sent']));

    $mail = Mail::sent(InvitationMail::class)->sole();
    $body = $mail->render();
    expect($mail->hasTo('pessoa.convidada@example.test'))->toBeTrue()
        ->and($body)->toContain('/invite/'.$this->token)->toContain('Climatiza Sul')->toContain('Técnico')->toContain('7 dias')
        ->and($mail->envelope()->subject)->toBe('[Demonstração] Você foi convidado para Climatiza Sul no ServiceFlow');
});

test('US-SEC-10: a job that runs twice, or is delivered again, sends one e-mail', function (): void {
    Mail::fake();

    runJob($this->job);
    runJob($this->job);
    runJob(clone $this->job);

    Mail::assertSentCount(1);
    expect(messageOf($this->a)->attempts)->toBe(1)->and($this->a->run(fn () => NotificationAttempt::query()->count()))->toBe(1);
});

test('a message that was cancelled (revoked, accepted or replaced) is not sent, and neither is a skipped one', function (string $status): void {
    Mail::fake();
    $this->a->run(fn () => Notification::query()->update(['status' => $status]));

    runJob($this->job);

    Mail::assertNothingSent();
    expect(messageOf($this->a)->status->value)->toBe($status);
})->with(['cancelled', 'skipped']);

test('AC-NOT-02-01: with no provider the e-mail is sent through the log driver and marked as a demonstration, never as real', function (): void {
    config(['mail.default' => 'log']);
    Mail::purge('log');
    $path = tempnam(sys_get_temp_dir(), 'sf-mail-log-');
    config(['logging.channels.mail-test' => ['driver' => 'single', 'path' => $path], 'mail.mailers.log.channel' => 'mail-test']);
    Mail::purge('log');

    runJob($this->job);

    $logged = (string) file_get_contents($path);
    @unlink($path);
    expect(messageOf($this->a))->provider->toBe('log')->status->value->toBe('sent')
        // the log driver writes the raw message: header, subject (encoded) and quoted-printable body
        ->and($logged)->toContain('X-ServiceFlow-Mode: demo')->toContain('=5BDemonstra=C3=A7=C3=A3o=5D')
        ->and(quoted_printable_decode($logged))->toContain('Modo de demonstração');

    $row = $this->owner->get('/api/v1/invitations')->json('data.0');
    OpenApiContract::assertOperation($this->owner->get('/api/v1/invitations'), 'listInvitations');
    expect($row['delivery_status'])->toBe('sent_mock');
    $this->owner->get('/api/v1/companies/current')->assertJsonPath('data.email_delivery_mode', 'demo');
});

test('a real provider is marked as sent (not mock) and the mail has no demonstration mark', function (): void {
    config(['mail.default' => 'smtp']);
    Mail::fake();

    runJob($this->job);

    expect(messageOf($this->a))->provider->toBe('smtp');
    expect($this->owner->get('/api/v1/invitations')->json('data.0.delivery_status'))->toBe('sent');
    $mail = Mail::sent(InvitationMail::class)->sole();
    expect($mail->render())->not->toContain('emonstra')->and($mail->envelope()->subject)->toBe('Você foi convidado para Climatiza Sul no ServiceFlow');
});

test('US-NOT-01: a provider that fails twice and then answers is sent with three tries, each recorded with the class of the error only', function (): void {
    $transport = failingMailer(failures: 2);

    foreach ([1, 2] as $try) {
        try {
            runJob($this->job);
            $this->fail('the failure should reach the queue');
        } catch (JobFailure $e) {
            expect($e->originalClass)->toBe(TransportException::class)
                ->and($e->getMessage())->not->toContain($this->token)->toContain('[redacted]');
        }

        $message = messageOf($this->a);
        expect($message->status->value)->toBe('retrying')->and($message->attempts)->toBe($try)->and($message->next_attempt_at)->not->toBeNull()
            ->and($message->last_error)->toBe(TransportException::class);
    }

    runJob($this->job);

    $message = messageOf($this->a);
    expect($message->status->value)->toBe('sent')->and($message->attempts)->toBe(3)->and($message->next_attempt_at)->toBeNull()->and($message->last_error)->toBeNull()
        ->and($transport->sent)->toBe(1);
    $this->a->run(function (): void {
        $attempts = NotificationAttempt::query()->orderBy('attempted_at')->orderBy('id')->get();
        expect($attempts->pluck('outcome')->all())->toBe(['retryable', 'retryable', 'sent'])
            ->and($attempts->pluck('error')->filter()->unique()->all())->toBe([TransportException::class])
            ->and(json_encode($attempts->toArray()))->not->toContain($this->token)->not->toContain('pessoa.convidada');
    });
});

test('AC-NOT-01-02 and AC-TEN-06-04: when the tries run out the message is failed, the invitation stays and shows "falha no envio", and a resend sends a new one', function (): void {
    failingMailer(failures: 99);
    $last = null;

    for ($try = 1; $try <= 5; $try++) {
        try {
            runJob($this->job);
        } catch (JobFailure $e) {
            $last = $e;
        }
    }
    // what the queue does after the last try
    app(TenantContext::class)->run($this->a->id(), fn () => $this->job->failed($last));

    expect(messageOf($this->a))->status->value->toBe('failed')->attempts->toBe(5)
        ->and($last->getMessage())->not->toContain($this->token);
    $list = $this->owner->get('/api/v1/invitations');
    $list->assertJsonPath('data.0.status', 'pending')->assertJsonPath('data.0.delivery_status', 'failed');
    $this->a->run(fn () => expect(Invitation::query()->count())->toBe(1));

    // the resend is a new message with a new token; the failed one stays as history
    config(['mail.default' => 'array']);
    Mail::purge('array');
    $this->owner->post('/api/v1/invitations/'.$list->json('data.0.id').'/resend')->assertOk()->assertJsonPath('data.delivery_status', 'queued');
    $this->a->run(fn () => expect(Notification::query()->orderBy('created_at')->orderBy('id')->get()->map(fn ($m) => $m->status->value)->all())->toBe(['failed', 'queued']));
});

test('a permanent refusal (a 5xx answer) is one try and failed at once, with no retry', function (): void {
    failingMailer(failures: 99, code: 550);

    runJob($this->job);

    $message = messageOf($this->a);
    expect($message->status->value)->toBe('failed')->and($message->attempts)->toBe(1)->and($message->next_attempt_at)->toBeNull();
    $this->a->run(fn () => expect(NotificationAttempt::query()->pluck('outcome')->all())->toBe(['permanent']));
});

test('AC-NOT-01-03: a job of A that points at a message of B sends nothing and fails', function (): void {
    Mail::fake();
    $other = SignedIn::as($this, $this->b, 'owner');
    $other->post('/api/v1/invitations', ['email' => 'da.empresa.b@example.test', 'role_key' => 'dispatcher'])->assertCreated();
    $foreignMessage = (string) messageOf($this->b)->getKey();

    $forged = new SendInvitationEmail($this->a->id(), $foreignMessage, $this->job->email);
    runJob($forged);

    Mail::assertNothingSent();
    expect(messageOf($this->b))->status->value->toBe('queued')->attempts->toBe(0);
});

test('a revoked invitation cancels its waiting message: the link is never sent', function (): void {
    Mail::fake();
    $id = $this->owner->get('/api/v1/invitations')->json('data.0.id');

    $this->owner->post("/api/v1/invitations/$id/revoke")->assertNoContent();
    runJob($this->job);

    Mail::assertNothingSent();
    (new Browser($this))->get('/api/v1/invitations/'.$this->token)->assertStatus(410);
});
