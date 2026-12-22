<?php

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Cleanup;
use Tests\Support\Sql;
use Tests\Support\Tenants;

// data-model.md 6.4: `notification_attempts` is append-only twice over. The privileges keep `sf_app` from UPDATE and DELETE; the
// trigger keeps everybody else from UPDATE (even the owner of the table, who has the privilege) and from DELETE (only `sf_maintenance`).

beforeEach(function (): void {
    Cleanup::all();
    $this->a = Tenants::create('Empresa A');
    $this->notification = (string) Str::uuid7();
    $this->attempt = (string) Str::uuid7();
    DB::connection('pgsql_owner')->transaction(function (): void {
        Sql::tenant('pgsql_owner', $this->a->id());
        DB::connection('pgsql_owner')->insert("insert into notifications (id, company_id, type, recipient_email, locale, dedup_key) values (?, ?, 'invitation', 'x@example.test', 'pt-BR', ?)", [$this->notification, $this->a->id(), str_repeat('a', 64)]);
        DB::connection('pgsql_owner')->insert("insert into notification_attempts (id, company_id, notification_id, outcome) values (?, ?, ?, 'sent')", [$this->attempt, $this->a->id(), $this->notification]);
    });
});

afterEach(fn () => Cleanup::all());

test('the trigger exists on the table, for UPDATE and DELETE', function (): void {
    $trigger = DB::connection('pgsql_owner')->selectOne("select pg_get_triggerdef(oid) as def from pg_trigger where tgname = 'notification_attempts_append_only' and not tgisinternal");

    expect($trigger->def)->toContain('BEFORE DELETE OR UPDATE ON public.notification_attempts')->toContain('forbid_append_only_change()');
});

test('the owner of the table, who holds the privileges, is refused UPDATE and DELETE by the trigger (restrict_violation); sf_app is refused by the privilege', function (): void {
    $owner = fn (string $sql) => Sql::state(function () use ($sql): void {
        Sql::tenant('pgsql_owner', $this->a->id());
        DB::connection('pgsql_owner')->statement($sql, [$this->attempt]);
    }, 'pgsql_owner');

    expect($owner("update notification_attempts set outcome = 'permanent' where id = ?"))->toBe('23001')
        ->and($owner('delete from notification_attempts where id = ?'))->toBe('23001')
        ->and(Sql::state(function (): void {
            Sql::tenant('pgsql', $this->a->id());
            DB::statement("update notification_attempts set outcome = 'permanent' where id = ?", [$this->attempt]);
        }))->toBe('42501');

    Sql::tenant('pgsql_owner', $this->a->id());
    expect(DB::connection('pgsql_owner')->selectOne('select outcome from notification_attempts where id = ?', [$this->attempt])->outcome)->toBe('sent');
});
