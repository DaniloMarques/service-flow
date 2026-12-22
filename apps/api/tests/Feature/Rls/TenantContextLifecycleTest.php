<?php

use App\Modules\Identity\Models\Role;
use App\Modules\Tenancy\Jobs\TenantAwareJob;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;
use Tests\Support\Jobs\FailingTenantJob;
use Tests\Support\Jobs\LeakingJob;
use Tests\Support\Jobs\ObserveTenantJob;
use Tests\Support\Jobs\UnscopedReaderJob;
use Tests\Support\Sql;
use Tests\Support\Tenants;

// ISO-43 (multi-tenancy.md 4.4, 12.5): the set_config/RESET cycle never leaks a tenant.

uses(DatabaseTransactions::class);

beforeEach(function (): void {
    $this->a = Tenants::create('Empresa A');
    $this->b = Tenants::create('Empresa B');
});

test('set and clear mirror the tenant into the database session', function (): void {
    $context = app(TenantContext::class);

    $context->set($this->a->id(), $this->a->owner->getKey(), 'owner');
    expect(Sql::session())->toBe(['company' => $this->a->id(), 'user' => $this->a->owner->getKey()])
        ->and($context->id())->toBe($this->a->id())
        ->and($context->roleKey())->toBe('owner');

    $context->clear();
    expect(Sql::session())->toBe(['company' => '', 'user' => ''])
        ->and($context->idOrNull())->toBeNull();
});

test('run restores the previous tenant afterwards, also when the callback throws', function (): void {
    $context = app(TenantContext::class);
    $context->set($this->a->id());

    $thrown = null;
    try {
        $context->run($this->b->id(), function (): void {
            throw new RuntimeException('boom');
        });
    } catch (RuntimeException $e) {
        $thrown = $e;
    }

    expect($thrown)->not->toBeNull()
        ->and($context->id())->toBe($this->a->id())
        ->and(Sql::session()['company'])->toBe($this->a->id());

    $context->clear();
    expect(Sql::session()['company'])->toBe('');
});

test('ids that are not UUIDs are refused', function (): void {
    expect(fn () => app(TenantContext::class)->set('not-a-uuid'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => app(TenantContext::class)->setUser("x'; select 1 --"))->toThrow(InvalidArgumentException::class);
});

test('if the session cannot be reset, the connection is dropped so a new session starts clean', function (): void {
    $connection = Mockery::mock(Connection::class);
    $connection->shouldReceive('select')->once();
    $connection->shouldReceive('unprepared')->once()->andThrow(new RuntimeException('current transaction is aborted'));

    $db = Mockery::mock(DatabaseManager::class);
    $db->shouldReceive('connection')->andReturn($connection);
    $db->shouldReceive('disconnect')->once();

    $context = new TenantContext($db);
    $context->set($this->a->id());
    $context->clear();

    expect($context->idOrNull())->toBeNull();
});

test('ISO-43: one worker process runs a job of A, a job of B and a failing job without leaking a tenant', function (): void {
    ObserveTenantJob::$log = [];
    UnscopedReaderJob::$log = [];
    $between = [];

    // Registered after the provider listener, so it observes the state the worker really leaves.
    Event::listen(JobProcessing::class, function () use (&$between): void {
        $between[] = ['at' => 'before', 'session' => Sql::session()['company']];
    });
    Event::listen([JobProcessed::class, JobFailed::class], function () use (&$between): void {
        $between[] = ['at' => 'after', 'session' => Sql::session()['company']];
    });

    Queue::connection('redis')->clear('iso43');

    ObserveTenantJob::dispatch($this->a->id())->onQueue('iso43');
    LeakingJob::dispatch($this->b->id())->onQueue('iso43');        // leaves B in the database session
    UnscopedReaderJob::dispatch()->onQueue('iso43');                // must not see B or anything
    ObserveTenantJob::dispatch($this->b->id())->onQueue('iso43');
    FailingTenantJob::dispatch($this->a->id())->onQueue('iso43');   // throws after setting the context
    ObserveTenantJob::dispatch($this->a->id())->onQueue('iso43');   // the worker keeps going, clean

    $this->artisan('queue:work', ['connection' => 'redis', '--queue' => 'iso43', '--stop-when-empty' => true, '--tries' => 1, '--sleep' => 0, '--memory' => 2048])->assertSuccessful();

    $seen = array_map(fn (array $row): array => [$row['job'], $row['declared'], $row['context'], $row['session'], $row['roles_visible']], ObserveTenantJob::$log);

    expect($seen)->toBe([
        [ObserveTenantJob::class, $this->a->id(), $this->a->id(), $this->a->id(), 5],
        [ObserveTenantJob::class, $this->b->id(), $this->b->id(), $this->b->id(), 5],
        [FailingTenantJob::class, $this->a->id(), $this->a->id(), $this->a->id(), 5],
        [ObserveTenantJob::class, $this->a->id(), $this->a->id(), $this->a->id(), 5],
    ]);

    // The leak of B was wiped before the next job: raw SQL sees no tenant rows and no tenant in the session.
    expect(UnscopedReaderJob::$log)->toBe([['session' => '', 'roles_visible' => 0]]);

    // Between and after every job (success, leak, failure) the session is empty.
    expect($between)->toHaveCount(12)
        ->and(array_unique(array_column($between, 'session')))->toBe(['']);

    expect(DB::table('failed_jobs')->count())->toBe(1)
        ->and(app(TenantContext::class)->idOrNull())->toBeNull()
        ->and(Sql::session()['company'])->toBe('');
});

test('ISO-41: a tenant job needs a valid company id at dispatch time', function (): void {
    expect(fn () => new ObserveTenantJob('not-a-uuid'))->toThrow(InvalidArgumentException::class)
        ->and(fn () => new ObserveTenantJob(''))->toThrow(InvalidArgumentException::class);
});

test('a tenant job of a company that does not exist fails without touching data', function (): void {
    ObserveTenantJob::$log = [];
    Queue::connection('redis')->clear('iso41');

    ObserveTenantJob::dispatch('01a28f46-0000-7000-8000-000000000000')->onQueue('iso41');
    $this->artisan('queue:work', ['connection' => 'redis', '--queue' => 'iso41', '--stop-when-empty' => true, '--tries' => 1, '--sleep' => 0, '--memory' => 2048]);

    expect(ObserveTenantJob::$log)->toBe([])
        ->and(DB::table('failed_jobs')->count())->toBe(1)
        ->and(Sql::session()['company'])->toBe('');
});

test('ISO-49: tenant jobs do not use SerializesModels', function (): void {
    $traits = collect(class_uses_recursive(TenantAwareJob::class))->keys()->all();

    expect($traits)->not->toContain(SerializesModels::class)
        ->and(Role::class)->toBeString();
});
