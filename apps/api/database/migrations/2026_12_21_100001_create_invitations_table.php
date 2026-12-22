<?php

use App\Support\Database\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// data-model.md 5.4 and 7.8 (BR-USR-02, BR-USR-11). The token is never stored: only its SHA-256. The public acceptance
// finds the row by that hash without knowing the tenant, through a SECURITY DEFINER function owned by sf_maintenance
// and the daily sweep of old invitations (BR-USR-05) uses the same recipe, because the scheduler
// only has sf_app.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('invitations', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->uuid('company_id');
            $table->string('email', 254);
            $table->string('role_key', 30);
            // Portal invitations (customer role) are a future version: the column exists, the CHECK below keeps it empty until then.
            $table->uuid('customer_id')->nullable();
            $table->char('token_hash', 64);
            $table->timestampTz('expires_at', 6);
            $table->timestampTz('last_sent_at', 6)->nullable();
            $table->uuid('created_by');
            $table->timestampTz('accepted_at', 6)->nullable();
            $table->uuid('accepted_user_id')->nullable();
            $table->timestampTz('created_at', 6)->useCurrent();
            $table->timestampTz('updated_at', 6)->useCurrent();

            $table->foreign('company_id')->references('id')->on('companies');
            $table->foreign(['company_id', 'role_key'])->references(['company_id', 'key'])->on('roles');
            $table->foreign(['company_id', 'created_by'])->references(['company_id', 'user_id'])->on('company_user');
            $table->foreign('accepted_user_id')->references('id')->on('users');
            $table->unique(['company_id', 'id']);
            // The lookup of the public acceptance is by hash alone (the tenant is not known yet), so this unique is global.
            $table->unique('token_hash');
            $table->index(['company_id', 'created_by']);
            $table->index('accepted_user_id');
            $table->index('expires_at');
        });

        DB::statement('ALTER TABLE invitations ADD CONSTRAINT invitations_email_check CHECK (email = lower(email))');
        DB::statement("ALTER TABLE invitations ADD CONSTRAINT invitations_role_check CHECK (role_key IN ('administrator', 'dispatcher', 'technician'))");
        DB::statement("ALTER TABLE invitations ADD CONSTRAINT invitations_customer_check CHECK ((role_key = 'customer') = (customer_id IS NOT NULL))");
        // One pending invitation per e-mail and company (a re-invitation rotates the token of the same row).
        DB::statement('CREATE UNIQUE INDEX invitations_one_pending_per_email ON invitations (company_id, email) WHERE accepted_at IS NULL');
        DB::statement('CREATE INDEX invitations_by_company_created ON invitations (company_id, created_at DESC)');
        DB::statement('CREATE INDEX invitations_accepted_at ON invitations (accepted_at) WHERE accepted_at IS NOT NULL');

        Rls::tenantPolicy('invitations');
        // A revoked invitation is deleted (data-model.md 6.3, openapi revokeInvitation), so sf_app may DELETE.
        Rls::grantToApp('invitations', ['SELECT', 'INSERT', 'UPDATE', 'DELETE']);
        DB::statement('GRANT SELECT, DELETE ON invitations TO sf_maintenance');

        // migrate:fresh drops tables but not functions, and the functions belong to sf_maintenance: drop them as that role first.
        DB::unprepared('SET ROLE sf_maintenance; DROP FUNCTION IF EXISTS auth_find_invitation(char); DROP FUNCTION IF EXISTS prune_old_invitations(); RESET ROLE');
        DB::unprepared(<<<'SQL'
            CREATE FUNCTION auth_find_invitation(p_token_hash char(64))
            RETURNS TABLE (id uuid, company_id uuid, email varchar, role_key varchar, expires_at timestamptz, accepted_at timestamptz, created_by uuid)
            LANGUAGE sql STABLE SECURITY DEFINER SET search_path = pg_catalog, public
            AS $$ SELECT i.id, i.company_id, i.email, i.role_key, i.expires_at, i.accepted_at, i.created_by
                  FROM public.invitations i WHERE i.token_hash = p_token_hash $$;
            REVOKE ALL ON FUNCTION auth_find_invitation(char) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION auth_find_invitation(char) TO sf_app;

            CREATE FUNCTION prune_old_invitations() RETURNS bigint
            LANGUAGE sql SECURITY DEFINER SET search_path = pg_catalog, public
            AS $$ WITH removed AS (
                      DELETE FROM public.invitations
                      WHERE expires_at < now() - interval '30 days' OR accepted_at < now() - interval '30 days'
                      RETURNING 1
                  ) SELECT count(*) FROM removed $$;
            REVOKE ALL ON FUNCTION prune_old_invitations() FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION prune_old_invitations() TO sf_app;

            GRANT CREATE ON SCHEMA public TO sf_maintenance;
            ALTER FUNCTION auth_find_invitation(char) OWNER TO sf_maintenance;
            ALTER FUNCTION prune_old_invitations() OWNER TO sf_maintenance;
            REVOKE CREATE ON SCHEMA public FROM sf_maintenance;
            SQL);
    }

    public function down(): void
    {
        DB::unprepared('SET ROLE sf_maintenance; DROP FUNCTION IF EXISTS auth_find_invitation(char); DROP FUNCTION IF EXISTS prune_old_invitations(); RESET ROLE');
        Schema::dropIfExists('invitations');
    }
};
