<?php

use App\Support\Database\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// data-model.md 7.20 and 6.4. Append-only: sf_app only gets SELECT and INSERT, and a trigger refuses
// UPDATE and DELETE for every role except the retention DELETE of sf_maintenance.
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION forbid_append_only_change() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF TG_OP = 'DELETE' AND session_user = 'sf_maintenance' THEN
                    RETURN OLD;
                END IF;
                RAISE EXCEPTION 'table % is append-only (% refused)', TG_TABLE_NAME, TG_OP
                    USING ERRCODE = 'restrict_violation';
            END
            $$
            SQL);

        Schema::create('audit_logs', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->uuid('company_id');
            $table->string('entity_type', 40);
            $table->uuid('entity_id');
            $table->string('event_type', 60);
            $table->uuid('actor_user_id')->nullable();
            $table->string('actor_type', 10)->default('user');
            $table->timestampTz('occurred_at', 6);
            $table->jsonb('changes')->nullable();
            $table->jsonb('restricted_changes')->nullable();
            $table->text('reason')->nullable();
            $table->string('request_id', 64)->nullable();

            $table->foreign('company_id')->references('id')->on('companies');
            $table->unique(['company_id', 'id']);
        });

        DB::statement("ALTER TABLE audit_logs ADD CONSTRAINT audit_logs_actor_type_check CHECK (actor_type IN ('user', 'customer', 'system'))");
        DB::statement('CREATE INDEX audit_logs_entity_timeline ON audit_logs (company_id, entity_type, entity_id, occurred_at DESC)');
        DB::statement('CREATE TRIGGER audit_logs_append_only BEFORE UPDATE OR DELETE ON audit_logs FOR EACH ROW EXECUTE FUNCTION forbid_append_only_change()');

        Rls::tenantPolicy('audit_logs');
        Rls::grantToApp('audit_logs', ['SELECT', 'INSERT']);
        DB::statement('GRANT SELECT, DELETE ON audit_logs TO sf_maintenance');

        Schema::create('audit_log_client_data', function (Blueprint $table): void {
            $table->uuid('company_id');
            $table->uuid('audit_log_id')->primary();
            $table->ipAddress('ip')->nullable();
            $table->text('user_agent')->nullable();
            $table->timestampTz('created_at', 6)->useCurrent();

            $table->foreign('company_id')->references('id')->on('companies');
            $table->foreign(['company_id', 'audit_log_id'])->references(['company_id', 'id'])->on('audit_logs')->cascadeOnDelete();
            $table->index('created_at');
        });

        // Only the 90-day purge by sf_maintenance may remove rows; UPDATE is refused for everyone.
        DB::statement('CREATE TRIGGER audit_log_client_data_no_update BEFORE UPDATE ON audit_log_client_data FOR EACH ROW EXECUTE FUNCTION forbid_append_only_change()');

        Rls::tenantPolicy('audit_log_client_data');
        Rls::grantToApp('audit_log_client_data', ['SELECT', 'INSERT']);
        DB::statement('GRANT SELECT, DELETE ON audit_log_client_data TO sf_maintenance');
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_log_client_data');
        Schema::dropIfExists('audit_logs');
        DB::statement('DROP FUNCTION IF EXISTS forbid_append_only_change()');
    }
};
