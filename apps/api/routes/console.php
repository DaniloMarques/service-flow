<?php

use App\Support\Health\Heartbeat;
use App\Support\Queue\HeartbeatJob;
use Illuminate\Support\Facades\Schedule;

// One scheduler process (`schedule:work`, container "scheduler") evaluates this every minute (async-cache-files.md 2).
// onOneServer() takes a lock in Valkey, so a second scheduler instance would not run the same task twice.

// Liveness: the scheduler marks itself, and queues a job whose execution marks the worker (health/ready reads both).
Schedule::call(fn () => app(Heartbeat::class)->beat(Heartbeat::SCHEDULER))
    ->name('heartbeat:scheduler')->everyMinute()->onOneServer();
Schedule::job(new HeartbeatJob)
    ->name('heartbeat:worker')->everyMinute()->onOneServer();

// Housekeeping (BR-SEC-12): reset tokens (1 h), device tokens after their grace period, failed jobs after 30 days.
Schedule::command('auth:clear-resets')->daily()->onOneServer()->withoutOverlapping();
Schedule::command('auth:prune-remember-tokens')->daily()->onOneServer()->withoutOverlapping();
Schedule::command('queue:prune-failed --hours=720')->daily()->onOneServer()->withoutOverlapping();

// Expired Idempotency-Key rows (data-model.md 5.2 step 5): hourly, by a function that sees every company.
Schedule::command('idempotency:prune')->hourly()->onOneServer()->withoutOverlapping();

// Invitations expired or accepted more than 30 days ago (BR-USR-05): daily, by a function that sees every company.
Schedule::command('invitations:prune')->daily()->onOneServer()->withoutOverlapping();

// Attachments never confirmed, removed, stuck in verification or without a row (BR-WO-42): hourly, one job per company on the `files` queue.
Schedule::command('attachments:cleanup')->hourly()->onOneServer()->withoutOverlapping();
