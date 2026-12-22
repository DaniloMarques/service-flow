<?php

use App\Modules\Tenancy\Idempotency\IdempotencyKeyHeader;
use App\Modules\Tenancy\Idempotency\IdempotentResponse;
use App\Modules\Tenancy\Idempotency\RequestFingerprint;
use App\Modules\Tenancy\Idempotency\RunIdempotently;
use App\Modules\Tenancy\TenantContext;
use App\Support\Http\ProblemException;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Cleanup;
use Tests\Support\Tenants;

// the production idempotency (data-model.md 5.2, 7.9). The concurrency proof with real processes is in the concurrency tests
// (tests/Feature/Concurrency); here the rules that do not need parallel processes.

beforeEach(function (): void {
    Cleanup::all();
    $this->a = Tenants::create('Empresa A');
    $this->b = Tenants::create('Empresa B');
});

afterEach(fn () => Cleanup::all());

/** Runs one protected creation as a user of a company; the creation counts how many times it ran. */
function protectedCreation(object $tenant, ?string $key, array $payload, int &$runs, ?string $userId = null, string $route = 'things.store'): mixed
{
    return app(TenantContext::class)->run($tenant->id(), function () use ($key, $payload, &$runs, $route) {
        return app(RunIdempotently::class)->handle($route, $key, RequestFingerprint::of($payload), function () use (&$runs): IdempotentResponse {
            $runs++;
            $id = (string) Str::uuid7();

            return new IdempotentResponse(201, ['id' => $id, 'run' => $runs], 'thing', $id);
        });
    }, $userId ?? $tenant->owner->getKey());
}

test('the first request runs the creation and stores the response; the same key and body replays it without running again', function (): void {
    $runs = 0;

    $first = protectedCreation($this->a, 'key-1', ['name' => 'Ana'], $runs);
    $again = protectedCreation($this->a, 'key-1', ['name' => 'Ana'], $runs);

    expect($runs)->toBe(1)
        ->and($first->replayed)->toBeFalse()->and($first->status)->toBe(201)
        ->and($again->replayed)->toBeTrue()->and($again->status)->toBe(201)->and($again->body)->toBe($first->body);

    $row = DB::connection('maintenance')->selectOne('select * from idempotency_keys');
    expect($row->route)->toBe('things.store')
        ->and($row->resource_type)->toBe('thing')->and($row->resource_id)->toBe($first->body['id'])
        ->and((int) $row->response_status)->toBe(201)
        ->and($row->request_hash)->toBe(RequestFingerprint::of(['name' => 'Ana']))
        ->and(DB::connection('maintenance')->selectOne("select expires_at - created_at = interval '24 hours' as day from idempotency_keys")->day)->toBeTrue();
});

test('the same key with another body is 422 idempotency_key_reuse and creates nothing', function (): void {
    $runs = 0;
    protectedCreation($this->a, 'key-1', ['name' => 'Ana'], $runs);

    expect(fn () => protectedCreation($this->a, 'key-1', ['name' => 'Bia'], $runs))
        ->toThrow(fn (ProblemException $e) => expect($e->problemCode)->toBe('idempotency_key_reuse'));

    expect($runs)->toBe(1)->and(DB::connection('maintenance')->selectOne('select count(*) c from idempotency_keys')->c)->toBe(1);
});

test('scope is company, user and route: the same key elsewhere is another key and never returns a foreign resource', function (): void {
    $colleague = $this->a->addMember('dispatcher');
    $runs = 0;

    $mine = protectedCreation($this->a, 'shared', ['n' => 1], $runs);
    $inB = protectedCreation($this->b, 'shared', ['n' => 1], $runs);
    $byColleague = protectedCreation($this->a, 'shared', ['n' => 1], $runs, $colleague->getKey());
    $otherRoute = protectedCreation($this->a, 'shared', ['n' => 1], $runs, route: 'other.store');

    expect($runs)->toBe(4)
        ->and(array_unique([$mine->body['id'], $inB->body['id'], $byColleague->body['id'], $otherRoute->body['id']]))->toHaveCount(4)
        ->and(array_map(fn ($o) => $o->replayed, [$mine, $inB, $byColleague, $otherRoute]))->each->toBeFalse();

    // Row level security: B sees none of the rows of A
    app(TenantContext::class)->run($this->b->id(), function (): void {
        expect(DB::selectOne('select count(*) c from idempotency_keys')->c)->toBe(1);
    });
});

test('without a key the creation runs every time, in a transaction, and stores nothing', function (): void {
    $runs = 0;

    $one = protectedCreation($this->a, null, ['name' => 'Ana'], $runs);
    $two = protectedCreation($this->a, null, ['name' => 'Ana'], $runs);

    expect($runs)->toBe(2)->and($one->replayed)->toBeFalse()->and($two->replayed)->toBeFalse()
        ->and(DB::connection('maintenance')->selectOne('select count(*) c from idempotency_keys')->c)->toBe(0);
});

test('a failure inside the creation leaves no key behind, so the retry runs it', function (): void {
    $handler = fn (Closure $creation) => app(TenantContext::class)->run($this->a->id(), fn () => app(RunIdempotently::class)->handle('things.store', 'k', RequestFingerprint::of(['a' => 1]), $creation), $this->a->owner->getKey());

    expect(fn () => $handler(function (): IdempotentResponse {
        throw new RuntimeException('the creation failed');
    }))->toThrow(RuntimeException::class);

    expect(DB::connection('maintenance')->selectOne('select count(*) c from idempotency_keys')->c)->toBe(0);

    $retry = $handler(fn (): IdempotentResponse => new IdempotentResponse(201, ['ok' => true], 'thing', (string) Str::uuid7()));
    expect($retry->replayed)->toBeFalse();
});

test('a key needs a user of the company: the row refers to company_user by a composite foreign key', function (): void {
    $stranger = Tenants::create('Empresa C')->owner->getKey();

    expect(fn () => app(TenantContext::class)->run($this->a->id(), fn () => DB::insert(
        "insert into idempotency_keys (company_id, user_id, route, key, request_hash, expires_at) values (?, ?, 'r', 'k', ?, now() + interval '1 hour')",
        [$this->a->id(), $stranger, str_repeat('a', 64)],
    )))->toThrow(QueryException::class, 'idempotency_keys_company_id_user_id_foreign');
});

test('the hourly sweep deletes the expired keys of every company and keeps the valid ones', function (): void {
    $runs = 0;
    foreach ([$this->a, $this->b] as $tenant) {
        protectedCreation($tenant, 'old', ['n' => 1], $runs);
        protectedCreation($tenant, 'fresh', ['n' => 1], $runs);
        app(TenantContext::class)->run($tenant->id(), fn () => DB::update("update idempotency_keys set expires_at = now() - interval '1 minute' where key = 'old'"));
    }

    $this->artisan('idempotency:prune')->expectsOutput('Pruned 2 expired idempotency keys.')->assertExitCode(0);

    $left = DB::connection('maintenance')->select('select key from idempotency_keys order by company_id, key');
    expect(array_column($left, 'key'))->toBe(['fresh', 'fresh']);

    // The function is the only way: sf_app still cannot read another company's rows directly.
    expect(DB::selectOne('select count(*) c from idempotency_keys')->c)->toBe(0);
});

test('the request fingerprint ignores the order of the properties and keeps the order of lists', function (): void {
    expect(RequestFingerprint::of(['b' => 1, 'a' => ['y' => 2, 'x' => 1]]))->toBe(RequestFingerprint::of(['a' => ['x' => 1, 'y' => 2], 'b' => 1]))
        ->and(RequestFingerprint::of(['items' => [1, 2]]))->not->toBe(RequestFingerprint::of(['items' => [2, 1]]))
        ->and(RequestFingerprint::of(['name' => 'Ana']))->toHaveLength(64);
});

test('the Idempotency-Key header: absent is 422 idempotency_key_required when mandatory, null when optional; bad values are 422', function (): void {
    $request = fn (?string $value) => Request::create('/api/v1/x', 'POST', server: $value === null ? [] : ['HTTP_IDEMPOTENCY_KEY' => $value]);

    expect(IdempotencyKeyHeader::from($request('0b7e9c2a-key'), true))->toBe('0b7e9c2a-key')
        ->and(IdempotencyKeyHeader::from($request(null), false))->toBeNull()
        ->and(IdempotencyKeyHeader::from($request('  '), false))->toBeNull()
        ->and(fn () => IdempotencyKeyHeader::from($request(null), true))->toThrow(fn (ProblemException $e) => expect($e->problemCode)->toBe('idempotency_key_required'))
        ->and(fn () => IdempotencyKeyHeader::from($request(''), true))->toThrow(fn (ProblemException $e) => expect($e->problemCode)->toBe('idempotency_key_required'));

    foreach ([str_repeat('k', 256), 'with space', "tab\tkey", 'acentuação'] as $bad) {
        expect(fn () => IdempotencyKeyHeader::from($request($bad), false))
            ->toThrow(fn (ProblemException $e) => expect($e->problemCode)->toBe('validation_failed')->and($e->extensions['errors'])->toHaveKey('Idempotency-Key'));
    }

    expect(IdempotencyKeyHeader::from($request(str_repeat('k', 255)), false))->toHaveLength(255);
});
