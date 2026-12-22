<?php

namespace Tests\Support;

use App\Support\Database\Rls;
use Illuminate\Support\Facades\DB;

/**
 * Stand-in tables of the tests, created as sf_owner with the policy and the privileges the real tables get from the migration helper. Only
 * `tests_attachments` is left: `work_orders` is the real table (the concurrency tests run on it).
 */
final class TestTables
{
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
                verified_etag varchar(100),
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
