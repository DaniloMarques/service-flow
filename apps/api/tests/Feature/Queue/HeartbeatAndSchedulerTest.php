<?php

use App\Support\Health\Heartbeat;
use App\Support\Queue\HeartbeatJob;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Redis;
use Tests\Support\ResetValkey;

// heartbeat of the scheduler and of the worker feeding GET /api/health/ready; schedule every minute, onOneServer.

beforeEach(fn () => ResetValkey::all());

afterEach(fn () => ResetValkey::all());

test('the scheduler marks itself and queues the worker job every minute, on one server only', function (): void {
    $all = collect(app(Schedule::class)->events());
    $events = $all->keyBy(fn ($event) => $event->description);

    expect($events->keys()->all())->toContain('heartbeat:scheduler', 'heartbeat:worker');
    foreach (['heartbeat:scheduler', 'heartbeat:worker'] as $name) {
        expect($events[$name]->expression)->toBe('* * * * *')
            ->and($events[$name]->onOneServer)->toBeTrue($name);
    }

    // housekeeping tasks (BR-SEC-12) are daily, not overlapping and single server too
    foreach (['auth:clear-resets', 'auth:prune-remember-tokens', 'queue:prune-failed'] as $command) {
        $event = $all->first(fn ($e) => str_contains((string) $e->command, $command));
        expect($event)->not->toBeNull($command)
            ->and($event->expression)->toBe('0 0 * * *')
            ->and($event->onOneServer)->toBeTrue()
            ->and($event->withoutOverlapping)->toBeTrue();
    }
});

test('the heartbeat job writes the worker mark, valid for 3 minutes', function (): void {
    expect(app(Heartbeat::class)->isAlive(Heartbeat::WORKER))->toBeFalse();

    app()->call([new HeartbeatJob, 'handle']);

    $ttl = Redis::connection('default')->ttl(Heartbeat::WORKER);
    expect(app(Heartbeat::class)->isAlive(Heartbeat::WORKER))->toBeTrue()
        ->and($ttl)->toBeBetween(170, 180)
        ->and((new HeartbeatJob)->queue)->toBe('default')
        ->and(config('serviceflow.heartbeat.ttl_seconds'))->toBe(180);
});

test('ready is 200 only while both marks are fresh, 503 problem+json when one is missing', function (): void {
    $heartbeat = app(Heartbeat::class);

    $this->getJson('/api/health/ready')->assertStatus(503)->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonPath('code', 'service_unavailable');

    $heartbeat->beat(Heartbeat::SCHEDULER);
    $this->getJson('/api/health/ready')->assertStatus(503);

    $heartbeat->beat(Heartbeat::WORKER);
    $this->getJson('/api/health/ready')->assertOk()->assertJsonPath('data.checks.worker', 'ok')->assertJsonPath('data.checks.scheduler', 'ok');

    Redis::connection('default')->del(Heartbeat::SCHEDULER);
    $response = $this->getJson('/api/health/ready');
    $response->assertStatus(503);
    // the public body does not say which component is down
    expect($response->getContent())->not->toContain('scheduler')->not->toContain('worker');
});

test('a mark that is not renewed expires: ready turns 503 by itself', function (): void {
    $heartbeat = app(Heartbeat::class);
    $heartbeat->beat(Heartbeat::SCHEDULER);
    Redis::connection('default')->setex(Heartbeat::WORKER, 1, (string) time());

    $this->getJson('/api/health/ready')->assertOk();
    sleep(2);

    $this->getJson('/api/health/ready')->assertStatus(503);
});

/** @return list<string> the output of each `schedule:run` process */
function runScheduleProcesses(int $count, bool $concurrent): array
{
    $outputs = [];
    $running = [];
    foreach (range(1, $count) as $i) {
        $process = proc_open([PHP_BINARY, base_path('artisan'), 'schedule:run'], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, base_path(), [...getenv(), 'APP_ENV' => 'testing']);
        if ($concurrent) {
            $running[] = [$process, $pipes];
        } else {
            $outputs[] = stream_get_contents($pipes[1]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            proc_close($process);
        }
    }
    foreach ($running as [$process, $pipes]) {
        $outputs[] = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);
    }

    return $outputs;
}

/** Start right after a minute boundary has room left, so that every process sees the same minute. */
function waitForRoomInTheMinute(int $untilSecond = 40): void
{
    while ((int) date('s') > $untilSecond) {
        usleep(500_000);
    }
}

test('onOneServer: concurrent schedule:run processes in the same minute run the minute jobs once', function (): void {
    waitForRoomInTheMinute();

    $outputs = runScheduleProcesses(3, concurrent: true);
    $all = implode("\n", $outputs);

    // One HeartbeatJob on the default queue, not three; the other two processes say they skipped it
    expect(Redis::connection('queue')->llen('queues:default'))->toBe(1)
        ->and(substr_count($all, 'Running [heartbeat:worker]'))->toBe(1)
        ->and(substr_count($all, 'Skipping [heartbeat:worker] because the command already ran on another server'))->toBe(2)
        ->and(substr_count($all, 'Running [heartbeat:scheduler]'))->toBe(1);
    expect(app(Heartbeat::class)->isAlive(Heartbeat::SCHEDULER))->toBeTrue();
});

test('onOneServer: a second schedule:run in the same minute is skipped because the lock lives in Valkey', function (): void {
    waitForRoomInTheMinute();

    [$first, $second] = runScheduleProcesses(2, concurrent: false);

    expect($first)->toContain('Running [heartbeat:worker]')
        ->and($second)->toContain('Skipping [heartbeat:worker] because the command already ran on another server')
        ->and($second)->not->toContain('Running [heartbeat:worker]')
        ->and(Redis::connection('queue')->llen('queues:default'))->toBe(1);
});
