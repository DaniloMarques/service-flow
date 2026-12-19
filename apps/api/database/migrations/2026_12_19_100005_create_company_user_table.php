<?php

use App\Support\Database\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// data-model.md 7.3. The role lives on the link. customer_id has no foreign key yet:
// the customers table is created in the MVP and that migration adds (company_id, customer_id).
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('company_user', function (Blueprint $table): void {
            $table->uuid('company_id');
            $table->uuid('user_id');
            $table->string('role_key', 30);
            $table->uuid('customer_id')->nullable();
            $table->string('status', 10)->default('active');
            $table->uuid('invited_by')->nullable();
            $table->timestampTz('joined_at', 6)->useCurrent();
            $table->timestampTz('deactivated_at', 6)->nullable();
            $table->uuid('deactivated_by')->nullable();
            $table->timestampTz('created_at', 6)->useCurrent();
            $table->timestampTz('updated_at', 6)->useCurrent();

            $table->primary(['company_id', 'user_id']);
            $table->foreign('company_id')->references('id')->on('companies');
            $table->foreign('user_id')->references('id')->on('users');
            $table->foreign(['company_id', 'role_key'])->references(['company_id', 'key'])->on('roles');
            $table->foreign(['company_id', 'invited_by'])->references(['company_id', 'user_id'])->on('company_user');
            $table->foreign(['company_id', 'deactivated_by'])->references(['company_id', 'user_id'])->on('company_user');
            $table->index(['company_id', 'role_key', 'status']);
        });

        DB::statement("ALTER TABLE company_user ADD CONSTRAINT company_user_status_check CHECK (status IN ('active', 'inactive'))");
        DB::statement("ALTER TABLE company_user ADD CONSTRAINT company_user_customer_check CHECK ((role_key = 'customer') = (customer_id IS NOT NULL))");
        DB::statement("ALTER TABLE company_user ADD CONSTRAINT company_user_deactivation_check CHECK ((status = 'inactive') = (deactivated_at IS NOT NULL))");
        // BR-TEN-12: exactly one Owner per company.
        DB::statement("CREATE UNIQUE INDEX company_user_one_owner ON company_user (company_id) WHERE role_key = 'owner'");
        // Companies of a user at login and, later, in the company selector.
        DB::statement("CREATE INDEX company_user_active_by_user ON company_user (user_id) WHERE status = 'active'");

        // Login lists the links of the account before there is an active company (multi-tenancy.md 4.2).
        Rls::customPolicy(
            'company_user',
            'company_id = '.Rls::TENANT_EXPRESSION.' OR user_id = '.Rls::USER_EXPRESSION,
            'company_id = '.Rls::TENANT_EXPRESSION,
        );
        // Links are deactivated, never deleted (BR-USR-06).
        Rls::grantToApp('company_user', ['SELECT', 'INSERT', 'UPDATE']);
    }

    public function down(): void
    {
        Schema::dropIfExists('company_user');
    }
};
