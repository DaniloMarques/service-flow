<?php

use App\Modules\Audit\Actions\RecordAuditEvent;
use App\Modules\Audit\AuditCatalog;
use App\Modules\Audit\AuditChanges;
use App\Modules\Audit\Models\AuditLog;
use App\Modules\Audit\Models\AuditLogClientData;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Cleanup;
use Tests\Support\Tenants;

// the production writer of audit_logs (data-model.md 6 and 7.20). Immutability of the rows is proved by ISO-37 in
// RolesAndPrivilegesTest (UPDATE and DELETE refused to sf_app, the owner and maintenance UPDATE).

beforeEach(function (): void {
    Cleanup::all();
    $this->a = Tenants::create('Empresa A');
    $this->b = Tenants::create('Empresa B');
});

afterEach(fn () => Cleanup::all());

/** Makes the next RecordAuditEvent see an HTTP request, as AssignRequestId leaves it. */
function auditHttpRequest(string $requestId = '01TESTREQUESTID', string $ip = '203.0.113.9', string $agent = 'PHPUnit Browser/1.0'): void
{
    $request = Request::create('/api/v1/customers', 'POST', server: ['REMOTE_ADDR' => $ip, 'HTTP_USER_AGENT' => $agent]);
    $request->attributes->set('request_id', $requestId);
    app()->instance('request', $request);
}

function auditRecord(string $eventType, string $entityId, array $changes = [], array $restricted = [], ?string $reason = null): AuditLog
{
    return app(RecordAuditEvent::class)->handle($eventType, $entityId, $changes, $restricted, $reason);
}

test('an event of the catalog is stored with actor, request id, entity and changes, and the client data of the request', function (): void {
    $entityId = (string) Str::uuid7();
    auditHttpRequest();

    $log = $this->a->run(fn () => auditRecord('customer.updated', $entityId, ['name' => ['old' => 'Ana', 'new' => 'Ana Souza']], reason: 'cadastro corrigido'));

    $this->a->run(function () use ($log, $entityId): void {
        $row = AuditLog::query()->findOrFail($log->getKey());
        expect($row->company_id)->toBe($this->a->id())
            ->and($row->entity_type)->toBe('customer')
            ->and($row->entity_id)->toBe($entityId)
            ->and($row->event_type)->toBe('customer.updated')
            ->and($row->actor_user_id)->toBe($this->a->owner->getKey())
            ->and($row->actor_type)->toBe('user')
            ->and($row->changes)->toEqual(['name' => ['old' => 'Ana', 'new' => 'Ana Souza']])
            ->and($row->restricted_changes)->toBeNull()
            ->and($row->reason)->toBe('cadastro corrigido')
            ->and($row->request_id)->toBe('01TESTREQUESTID');

        $client = AuditLogClientData::query()->findOrFail($log->getKey());
        expect($client->ip)->toBe('203.0.113.9')->and($client->user_agent)->toBe('PHPUnit Browser/1.0');
    });
});

test('an event of a job or command has no client data and a system actor when there is no user', function (): void {
    app()->instance('request', Request::create('/'));
    $entityId = (string) Str::uuid7();

    $log = app(TenantContext::class)->run($this->a->id(), fn () => auditRecord('company.settings_updated', $entityId, ['timezone' => ['old' => 'UTC', 'new' => 'America/Sao_Paulo']]));

    app(TenantContext::class)->run($this->a->id(), function () use ($log): void {
        $row = AuditLog::query()->findOrFail($log->getKey());
        expect($row->actor_user_id)->toBeNull()->and($row->actor_type)->toBe('system')->and($row->request_id)->toBeNull()
            ->and(AuditLogClientData::query()->count())->toBe(0);
    });
});

test('an event outside the catalog is refused, and so is an authentication event', function (): void {
    foreach (['auth.login.succeeded', 'customer.deleted', 'unknown', 'work_order.'] as $eventType) {
        expect(AuditCatalog::isKnown($eventType))->toBeFalse($eventType);
        expect(fn () => $this->a->run(fn () => auditRecord($eventType, (string) Str::uuid7())))->toThrow(InvalidArgumentException::class);
    }

    expect(AuditLog::query()->withoutGlobalScopes()->count())->toBe(0);
});

test('sensitive fields are stored as changed only, never their values (BR-AUD-04)', function (): void {
    $log = $this->a->run(fn () => auditRecord('customer.updated', (string) Str::uuid7(), [
        'name' => ['old' => 'Ana', 'new' => 'Bia'],
        'document' => ['old' => '52998224725', 'new' => '11144477735'],
        'document_hash' => ['old' => 'a', 'new' => 'b'],
        'email' => ['old' => 'ana@example.test', 'new' => 'bia@example.test'],
        'phone' => ['old' => '5511999990000', 'new' => '5511999991111'],
        'internal_notes' => ['old' => 'x', 'new' => 'y'],
        'access_token' => ['old' => 's1', 'new' => 's2'],
    ]));

    $changes = $this->a->run(fn () => AuditLog::query()->findOrFail($log->getKey())->changes);

    expect($changes['name'])->toEqual(['old' => 'Ana', 'new' => 'Bia'])
        ->and(array_diff_key($changes, ['name' => 1]))->each->toBe(['changed' => true])
        ->and(array_keys($changes))->toEqualCanonicalizing(['name', 'document', 'document_hash', 'email', 'phone', 'internal_notes', 'access_token']);

    $stored = json_encode(DB::connection('maintenance')->select('select changes from audit_logs'));
    foreach (['52998224725', '11144477735', 'ana@example.test', '5511999990000', 's1'] as $secret) {
        expect($stored)->not->toContain($secret);
    }
});

test('financial values go to restricted_changes only, and nothing else may go there', function (): void {
    $service = (string) Str::uuid7();

    $log = $this->a->run(fn () => auditRecord('service.updated', $service, ['name' => ['old' => 'A', 'new' => 'B']], ['reference_price' => ['old' => '100.00', 'new' => '120.00']]));
    expect($this->a->run(fn () => AuditLog::query()->findOrFail($log->getKey())->restricted_changes))->toEqual(['reference_price' => ['old' => '100.00', 'new' => '120.00']]);

    expect(fn () => $this->a->run(fn () => auditRecord('service.updated', $service, ['reference_price' => ['old' => '1', 'new' => '2']])))->toThrow(InvalidArgumentException::class, 'restricted_changes')
        ->and(fn () => $this->a->run(fn () => auditRecord('service.updated', $service, [], ['name' => ['old' => 'A', 'new' => 'B']])))->toThrow(InvalidArgumentException::class, 'not financial');
});

test('AuditChanges::between lists only the audited fields that differ', function (): void {
    expect(AuditChanges::between(['name' => 'A', 'city' => 'X', 'ignored' => 1], ['name' => 'B', 'city' => 'X', 'ignored' => 2], ['name', 'city']))
        ->toBe(['name' => ['old' => 'A', 'new' => 'B']])
        ->and(AuditChanges::between(['a' => 1], ['a' => 1], ['a']))->toBe([]);
});

test('company A events are invisible to company B (RLS) and company B cannot write for A', function (): void {
    $entityId = (string) Str::uuid7();
    $this->a->run(fn () => auditRecord('customer.created', $entityId));
    $this->b->run(fn () => auditRecord('customer.created', (string) Str::uuid7()));

    expect($this->a->run(fn () => AuditLog::query()->pluck('entity_id')->all()))->toBe([$entityId])
        ->and($this->b->run(fn () => AuditLog::query()->where('entity_id', $entityId)->count()))->toBe(0);

    // The tenant of the row is the tenant of the context, never an argument.
    expect(DB::connection('maintenance')->select('select distinct company_id from audit_logs order by 1'))->toHaveCount(2);
});

test('the event is part of the transaction of the fact: a rollback removes the event and its client data', function (): void {
    auditHttpRequest();

    expect(fn () => $this->a->run(fn () => DB::transaction(function (): void {
        auditRecord('customer.archived', (string) Str::uuid7());
        throw new RuntimeException('the fact failed after the event');
    })))->toThrow(RuntimeException::class);

    expect(DB::connection('maintenance')->selectOne('select count(*) c from audit_logs')->c)->toBe(0)
        ->and(DB::connection('maintenance')->selectOne('select count(*) c from audit_log_client_data')->c)->toBe(0);
});

test('events of one transaction share the instant they are given and keep the order of creation by id', function (): void {
    $instant = Carbon::parse('2026-12-20 10:00:00.123456', 'UTC');
    $entityId = (string) Str::uuid7();

    $ids = $this->a->run(function () use ($instant, $entityId): array {
        return DB::transaction(function () use ($instant, $entityId): array {
            $writer = app(RecordAuditEvent::class);

            return array_map(fn (string $event): string => $writer->handle($event, $entityId, occurredAt: $instant)->getKey(), ['work_order.created', 'work_order.assigned', 'work_order.scheduled']);
        });
    });

    $rows = DB::connection('maintenance')->select("select id, to_char(occurred_at, 'YYYY-MM-DD HH24:MI:SS.US') as at from audit_logs order by occurred_at, id");

    expect(array_column($rows, 'id'))->toBe($ids)
        ->and(array_unique(array_column($rows, 'at')))->toBe(['2026-12-20 10:00:00.123456']);
});
