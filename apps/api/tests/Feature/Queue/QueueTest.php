<?php

use App\Support\Queue\QueueProfile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Tests\Support\Cleanup;
use Tests\Support\Jobs\InviteMailStub;
use Tests\Support\Jobs\RecordingJob;
use Tests\Support\QueueWorker;
use Tests\Support\ResetValkey;
use Tests\Support\Tenants;

// queue topology with a REAL worker process: four queues in order, retries with backoff and jitter,
// failed_jobs, retry_after above the longest timeout, and the encrypted payload of the invitation job.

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

test('L-A2: the invitation job payload is encrypted in Valkey, and the failure leaks the token nowhere', function (): void {
    $tenant = Tenants::create('Empresa Convite');
    $token = 'tok_'.bin2hex(random_bytes(24));

    dispatch(new InviteMailStub($tenant->id(), $token));

    $raw = (string) Redis::connection('queue')->lindex('queues:notifications', 0);
    expect($raw)->not->toContain($token)
        ->and(json_decode($raw, true)['data']['command'])->not->toContain('InviteMailStub')
        ->and($raw)->toContain('Tests\\\\Support\\\\Jobs\\\\InviteMailStub');

    $output = (new QueueWorker(['LOG_CHANNEL' => 'json']))->start(stopWhenEmpty: true)->finish();

    $failed = DB::connection('pgsql_owner')->table('failed_jobs')->first();
    expect($failed)->not->toBeNull()
        ->and($failed->payload)->not->toContain($token)
        ->and($failed->exception)->not->toContain($token)
        ->and($failed->exception)->toContain('[redacted]')
        ->and($failed->exception)->toContain('RuntimeException')
        ->and($output)->not->toContain($token);
});

test('the worker restores the tenant of the job and leaves none behind (ISO-43 in a real worker)', function (): void {
    $a = Tenants::create('Empresa A');
    $b = Tenants::create('Empresa B');

    dispatch(new InviteMailStub($a->id(), 'secret-a'));
    dispatch(new InviteMailStub($b->id(), 'secret-b'));

    (new QueueWorker)->start(stopWhenEmpty: true)->finish();

    // both ran (and failed on purpose) as their own tenant: two rows, none for a missing tenant context
    expect(DB::connection('pgsql_owner')->table('failed_jobs')->count())->toBe(2);
    foreach (DB::connection('pgsql_owner')->table('failed_jobs')->pluck('exception') as $exception) {
        expect($exception)->toContain('RuntimeException')->not->toContain('NoTenantContext');
    }
});
