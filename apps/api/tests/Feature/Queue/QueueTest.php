<?php

use App\Modules\Identity\Actions\CreateInvitation;
use App\Modules\Notifications\Jobs\SendInvitationEmail;
use App\Modules\Notifications\Models\Notification;
use App\Support\Queue\QueueProfile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Symfony\Component\Mailer\Exception\UnexpectedResponseException;
use Tests\Support\Cleanup;
use Tests\Support\FakeSmtp;
use Tests\Support\Jobs\RecordingJob;
use Tests\Support\QueueWorker;
use Tests\Support\ResetValkey;
use Tests\Support\Tenant;
use Tests\Support\Tenants;

// queue topology with a REAL worker process: four queues in order, retries with backoff and jitter,
// failed_jobs, retry_after above the longest timeout, and the encrypted payload of the invitation job, now the production job SendInvitationEmail
// against a small SMTP server that refuses the message and quotes the link in its answer.

beforeEach(function (): void {
    ResetValkey::all();
    Cleanup::all();
});

afterEach(function (): void {
    ResetValkey::all();
    Cleanup::all();
});

test('job profiles: four queues with the attempts, timeouts and backoff of the table', function (): void {
    expect(QueueProfile::queues())->toBe(['notifications', 'files', 'default', 'maintenance'])
        ->and(QueueProfile::tries('notifications'))->toBe(5)->and(QueueProfile::timeout('notifications'))->toBe(30)
        ->and(QueueProfile::baseBackoff('notifications'))->toBe([60, 300, 1800, 7200, 21600])
        ->and(QueueProfile::tries('files'))->toBe(3)->and(QueueProfile::timeout('files'))->toBe(60)
        ->and(QueueProfile::baseBackoff('files'))->toBe([30, 120, 600])
        ->and(QueueProfile::tries('default'))->toBe(3)->and(QueueProfile::timeout('default'))->toBe(60)
        ->and(QueueProfile::tries('maintenance'))->toBe(3)->and(QueueProfile::timeout('maintenance'))->toBe(300);
});

test('retry_after is larger than the longest job timeout, with room to spare', function (): void {
    expect(QueueProfile::longestTimeout())->toBe(300)
        ->and(config('queue.connections.redis.retry_after'))->toBeGreaterThan(QueueProfile::longestTimeout())
        ->and(config('queue.connections.redis.retry_after'))->toBeGreaterThanOrEqual(QueueProfile::longestTimeout() + 30)
        ->and(config('queue.default'))->toBe('redis')
        ->and(config('queue.connections.redis.connection'))->toBe('queue');
});

test('a job dispatched inside a transaction reaches the queue only after the commit, and never when it rolls back', function (): void {
    $queue = Redis::connection('queue');
    $sizes = [];

    DB::transaction(function () use (&$sizes, $queue): void {
        dispatch(new RecordingJob('default', 'after-commit'));
        $sizes['inside'] = $queue->llen('queues:default');
    });
    $sizes['after commit'] = $queue->llen('queues:default');

    try {
        DB::transaction(function (): void {
            dispatch(new RecordingJob('default', 'rolled-back'));
            throw new RuntimeException('rollback');
        });
    } catch (RuntimeException) {
    }
    $sizes['after rollback'] = $queue->llen('queues:default');

    expect(config('queue.connections.redis.after_commit'))->toBeTrue()
        ->and($sizes)->toBe(['inside' => 0, 'after commit' => 1, 'after rollback' => 1]);
});

test('backoff carries jitter: every delay stays within 20% of its base and the values are not all equal', function (): void {
    $samples = [];
    foreach (range(1, 200) as $i) {
        $samples[] = QueueProfile::backoff('notifications');
    }

    foreach (QueueProfile::baseBackoff('notifications') as $position => $base) {
        $column = array_column($samples, $position);
        expect(min($column))->toBeGreaterThanOrEqual((int) floor($base * 0.8))
            ->and(max($column))->toBeLessThanOrEqual((int) ceil($base * 1.2))
            ->and(count(array_unique($column)))->toBeGreaterThan(10);
        // the average sits near the base: jitter is symmetric
        expect(array_sum($column) / count($column))->toBeBetween($base * 0.95, $base * 1.05);
    }
});

test('a real worker consumes the four queues in the order notifications, files, default, maintenance', function (): void {
    // Dispatched in the opposite order on purpose
    foreach (['maintenance', 'default', 'files', 'notifications'] as $queue) {
        dispatch(new RecordingJob($queue, "job-$queue"));
    }
    expect(Redis::connection('queue')->llen('queues:notifications'))->toBe(1)
        ->and(Redis::connection('queue')->llen('queues:maintenance'))->toBe(1);

    (new QueueWorker)->start(stopWhenEmpty: true)->finish();

    expect(Redis::connection('default')->lrange('probe:order', 0, -1))->toBe([
        'job-notifications@notifications', 'job-files@files', 'job-default@default', 'job-maintenance@maintenance',
    ]);
});

test('a failing job is retried after the backoff and succeeds on the third attempt', function (): void {
    dispatch(new RecordingJob('notifications', 'flaky', failTimes: 2, maxTries: 3));

    $worker = (new QueueWorker)->start();
    $done = $worker->waitUntil(fn () => Redis::connection('default')->get('probe:done:flaky') === '1', 25);
    $worker->stop();

    $times = array_map('floatval', Redis::connection('default')->lrange('probe:times:flaky', 0, -1));
    expect($done)->toBeTrue()
        ->and(count($times))->toBe(3)
        // backoff of 1 s and 2 s (+-20%, rounded, at least 1 s): the retries did not happen instantly
        ->and($times[1] - $times[0])->toBeGreaterThanOrEqual(0.9)
        ->and($times[2] - $times[1])->toBeGreaterThanOrEqual(1.4)
        ->and(DB::connection('pgsql_owner')->table('failed_jobs')->count())->toBe(0);
});

test('a job that exhausts its attempts ends in failed_jobs after the configured number of tries', function (): void {
    dispatch(new RecordingJob('files', 'doomed', failTimes: 99, maxTries: 2));

    $worker = (new QueueWorker)->start();
    $failed = $worker->waitUntil(fn () => DB::connection('pgsql_owner')->table('failed_jobs')->count() === 1, 25);
    $worker->stop();

    expect($failed)->toBeTrue()
        ->and((int) Redis::connection('default')->get('probe:attempts:doomed'))->toBe(2)
        ->and(DB::connection('pgsql_owner')->table('failed_jobs')->value('queue'))->toBe('files');
});

/** An invitation of a company, made by its owner through the production action; the job reaches the real queue after the commit. */
function invitationJobFor(Tenant $tenant, string $email): SendInvitationEmail
{
    $tenant->run(fn () => app(CreateInvitation::class)->handle($tenant->owner, $email, 'technician'));

    $raw = json_decode((string) Redis::connection('queue')->rpop('queues:notifications'), true);
    // the payload is decrypted here the way the worker does it; the list of the queue is put back for the worker to take
    Redis::connection('queue')->rpush('queues:notifications', json_encode($raw));
    $command = unserialize(decrypt($raw['data']['command']));
    expect($command)->toBeInstanceOf(SendInvitationEmail::class);

    return $command;
}

test('production job: the invitation job payload is encrypted in Valkey, and a refusal that quotes the link leaks the token nowhere', function (): void {
    $smtp = new FakeSmtp(550);
    $tenant = Tenants::create('Empresa Convite');

    $job = invitationJobFor($tenant, 'convidada@example.test');
    $token = $job->email->token;
    $raw = (string) Redis::connection('queue')->lindex('queues:notifications', 0);

    expect($token)->toHaveLength(43)
        ->and($raw)->not->toContain($token)->not->toContain('convidada@example.test')
        ->and(json_decode($raw, true)['data']['command'])->not->toContain('SendInvitationEmail')
        ->and($raw)->toContain('App\\\\Modules\\\\Notifications\\\\Jobs\\\\SendInvitationEmail');

    $output = (new QueueWorker(['LOG_CHANNEL' => 'json', ...$smtp->env()]))->start(stopWhenEmpty: true)->finish();

    $failed = DB::connection('pgsql_owner')->table('failed_jobs')->first();
    expect($failed)->not->toBeNull()
        ->and($failed->queue)->toBe('notifications')
        ->and($failed->payload)->not->toContain($token)
        ->and($failed->exception)->not->toContain($token)->not->toContain('/invite/'.$token)
        ->and($failed->exception)->toContain('[redacted]')->toContain('UnexpectedResponseException')
        ->and($output)->not->toContain($token)->not->toContain('convidada@example.test');

    // the outbox row says what happened, with the class of the error and no text of the server
    $message = $tenant->run(fn () => Notification::query()->sole());
    expect($message->status->value)->toBe('failed')->and($message->attempts)->toBe(1)->and($message->last_error)->not->toContain($token)
        ->and($message->last_error)->toBe(UnexpectedResponseException::class);
});

test('production job: through a real worker and a real SMTP conversation the invitation e-mail is sent once, and the row ends sent', function (): void {
    $smtp = new FakeSmtp(250);
    $tenant = Tenants::create('Empresa Convite');
    invitationJobFor($tenant, 'recebe@example.test');

    (new QueueWorker($smtp->env()))->start(stopWhenEmpty: true)->finish();

    $message = $tenant->run(fn () => Notification::query()->sole());
    expect($message->status->value)->toBe('sent')->and($message->provider)->toBe('smtp')->and($message->attempts)->toBe(1)
        ->and(DB::connection('pgsql_owner')->table('failed_jobs')->count())->toBe(0)
        ->and(Redis::connection('queue')->llen('queues:notifications'))->toBe(0);
});

test('the worker restores the tenant of the job and leaves none behind (ISO-43 in a real worker)', function (): void {
    $smtp = new FakeSmtp(550);
    $a = Tenants::create('Empresa A');
    $b = Tenants::create('Empresa B');

    invitationJobFor($a, 'a@example.test');
    invitationJobFor($b, 'b@example.test');

    (new QueueWorker($smtp->env()))->start(stopWhenEmpty: true)->finish();

    // both ran (and were refused on purpose) as their own tenant: two rows, none for a missing tenant context
    expect(DB::connection('pgsql_owner')->table('failed_jobs')->count())->toBe(2);
    foreach (DB::connection('pgsql_owner')->table('failed_jobs')->pluck('exception') as $exception) {
        expect($exception)->toContain('UnexpectedResponseException')->not->toContain('NoTenantContext');
    }
    foreach ([$a, $b] as $tenant) {
        expect($tenant->run(fn () => Notification::query()->sole()->status->value))->toBe('failed');
    }
});
