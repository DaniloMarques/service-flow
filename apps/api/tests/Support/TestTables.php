<?php

namespace Tests\Support;

use App\Support\Database\Rls;
use Illuminate\Support\Facades\DB;

/**
 * Stand-ins for work_orders and idempotency_keys (MVP tables), created by the tests as sf_owner
 * with the same shape as data-model.md 5.1, 5.2 and 7.9, to test concurrency before the real tables exist.
 */
final class TestTables
{
    public static function create(): void
    {
        $owner = DB::connection('pgsql_owner');
        $owner->unprepared('DROP TABLE IF EXISTS tests_attachments, tests_idempotency_keys, tests_work_orders');

        // Same expression as data-model.md 5.1 (the ::text on the year is explicit; PostgreSQL 18 accepts it without).
        $owner->unprepared(<<<'SQL'
            CREATE TABLE tests_work_orders (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                company_id uuid NOT NULL REFERENCES companies (id),
                number_seq bigint NOT NULL,
                number_year smallint NOT NULL,
                number varchar(32) GENERATED ALWAYS AS (
                    'OS-' || number_year::text || '-' ||
                    CASE WHEN number_seq > 999999 THEN number_seq::text ELSE lpad(number_seq::text, 6, '0') END
                ) STORED,
                created_by uuid,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                UNIQUE (company_id, id),
                UNIQUE (company_id, number_seq),
                UNIQUE (company_id, number)
            )
            SQL);

        $owner->unprepared(<<<'SQL'
            CREATE TABLE tests_idempotency_keys (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                company_id uuid NOT NULL REFERENCES companies (id),
                user_id uuid NOT NULL,
                route varchar(100) NOT NULL,
                key varchar(255) NOT NULL,
                request_hash char(64) NOT NULL,
                response_status smallint,
                response_body jsonb,
                resource_type varchar(40),
                resource_id uuid,
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                expires_at timestamptz(6) NOT NULL,
                UNIQUE (company_id, id),
                UNIQUE (company_id, user_id, route, key),
                FOREIGN KEY (company_id, user_id) REFERENCES company_user (company_id, user_id)
            )
            SQL);
        $owner->unprepared('CREATE INDEX tests_idempotency_keys_expires_at ON tests_idempotency_keys (expires_at)');

        // Same policy and privileges the real tables get from the migration helper.
        foreach (['tests_work_orders', 'tests_idempotency_keys'] as $table) {
            DB::connection('pgsql_owner')->unprepared(self::policySql($table));
        }
    }

    /**
     * Stand-in for work_order_attachments (data-model.md 7.22) read by the proof repository of the delivery proofs.
     * `assigned_user_id` stands for the technician assigned to the order of the attachment (visibility, BR-PER-04).
     *
     * @return list<string>
     */
    public static function attachmentsSql(): array
    {
        return [
            'DROP TABLE IF EXISTS tests_attachments',
            <<<'SQL'
            CREATE TABLE tests_attachments (
                id uuid PRIMARY KEY DEFAULT uuidv7(),
                company_id uuid NOT NULL REFERENCES companies (id),
                assigned_user_id uuid,
                original_filename varchar(255),
                content_type varchar(100) NOT NULL,
                declared_size_bytes bigint NOT NULL,
                verified_size_bytes bigint,
                storage_key varchar(512) NOT NULL UNIQUE,
                status varchar(10) NOT NULL DEFAULT 'pending' CHECK (status IN ('pending', 'available', 'rejected')),
                rejection_reason varchar(30),
                deleted_at timestamptz(6),
                created_at timestamptz(6) NOT NULL DEFAULT now(),
                UNIQUE (company_id, id)
            )
            SQL,
            self::policySql('tests_attachments'),
        ];
    }

    public static function createAttachments(): void
    {
        foreach (self::attachmentsSql() as $statement) {
            DB::connection('pgsql_owner')->unprepared($statement);
        }
    }

    public static function dropAttachments(): void
    {
        DB::connection('pgsql_owner')->unprepared('DROP TABLE IF EXISTS tests_attachments');
    }

    public static function policySql(string $table): string
    {
        $expression = 'company_id = '.Rls::TENANT_EXPRESSION;

        return "ALTER TABLE $table ENABLE ROW LEVEL SECURITY;
                ALTER TABLE $table FORCE ROW LEVEL SECURITY;
                CREATE POLICY tenant_isolation ON $table USING ($expression) WITH CHECK ($expression);
                GRANT SELECT, INSERT, UPDATE, DELETE ON $table TO sf_app;
                GRANT SELECT ON $table TO sf_maintenance;";
    }
}
