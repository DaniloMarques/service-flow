<?php

use App\Support\Database\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// data-model.md 5.2 and 7.9. One row per (company, user, route, key), committed together with the fact it
// protects. resource_id is polymorphic (no foreign key). Expired rows are replaced on use and deleted by an hourly job.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('idempotency_keys', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->uuid('company_id');
            $table->uuid('user_id');
            $table->string('route', 100);
            $table->string('key', 255);
            $table->char('request_hash', 64);
            $table->smallInteger('response_status')->nullable();
            $table->jsonb('response_body')->nullable();
            $table->string('resource_type', 40)->nullable();
            $table->uuid('resource_id')->nullable();
            $table->timestampTz('created_at', 6)->useCurrent();
            $table->timestampTz('expires_at', 6);

            $table->foreign('company_id')->references('id')->on('companies');
            $table->foreign(['company_id', 'user_id'])->references(['company_id', 'user_id'])->on('company_user');
            $table->unique(['company_id', 'id']);
            $table->unique(['company_id', 'user_id', 'route', 'key']);
            $table->index('expires_at');
        });

        Rls::tenantPolicy('idempotency_keys');
        // The expired row of the same key is deleted by the request that reuses it; the hourly job (sf_maintenance) sweeps the rest.
        Rls::grantToApp('idempotency_keys', ['SELECT', 'INSERT', 'UPDATE', 'DELETE']);
        DB::statement('GRANT SELECT, DELETE ON idempotency_keys TO sf_maintenance');

        // The hourly sweep runs in the scheduler, which has only sf_app: a SECURITY DEFINER function owned by
        // sf_maintenance (BYPASSRLS) deletes the expired rows of every company.
        // migrate:fresh drops tables but not functions, and the function belongs to sf_maintenance: drop it as that role first.
        DB::unprepared('SET ROLE sf_maintenance; DROP FUNCTION IF EXISTS prune_expired_idempotency_keys(); RESET ROLE');
        DB::unprepared(<<<'SQL'
            CREATE FUNCTION prune_expired_idempotency_keys() RETURNS bigint
            LANGUAGE sql SECURITY DEFINER SET search_path = pg_catalog, public
            AS $$ WITH removed AS (DELETE FROM public.idempotency_keys WHERE expires_at <= now() RETURNING 1) SELECT count(*) FROM removed $$;
            REVOKE ALL ON FUNCTION prune_expired_idempotency_keys() FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION prune_expired_idempotency_keys() TO sf_app;
            GRANT CREATE ON SCHEMA public TO sf_maintenance;
            ALTER FUNCTION prune_expired_idempotency_keys() OWNER TO sf_maintenance;
            REVOKE CREATE ON SCHEMA public FROM sf_maintenance;
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('SET ROLE sf_maintenance; DROP FUNCTION IF EXISTS prune_expired_idempotency_keys(); RESET ROLE');
        Schema::dropIfExists('idempotency_keys');
    }
};
