<?php

use App\Support\Database\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// data-model.md 7.1. Root of the tenant: the policy compares the primary key with the session tenant.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('companies', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->string('name', 150);
            $table->string('phone', 30)->nullable();
            $table->string('address', 500)->nullable();
            $table->string('locale', 10)->default('pt-BR');
            $table->char('currency_code', 3)->default('BRL');
            $table->string('timezone', 64)->default('America/Sao_Paulo');
            $table->string('logo_storage_key', 512)->nullable();
            $table->string('logo_content_type', 50)->nullable();
            $table->timestampTz('currency_locked_at', 6)->nullable();
            $table->boolean('is_demo')->default(false);
            $table->timestampTz('closure_requested_at', 6)->nullable();
            $table->timestampTz('created_at', 6)->useCurrent();
            $table->timestampTz('updated_at', 6)->useCurrent();
        });

        DB::statement("ALTER TABLE companies ADD CONSTRAINT companies_locale_check CHECK (locale IN ('pt-BR', 'en'))");
        DB::statement("ALTER TABLE companies ADD CONSTRAINT companies_currency_code_check CHECK (currency_code ~ '^[A-Z]{3}\$')");

        Rls::tenantPolicy('companies', 'id');
        // No DELETE for the application: removing a tenant is the retention job of a future version (BR-SEC-12).
        Rls::grantToApp('companies', ['SELECT', 'INSERT', 'UPDATE']);
        DB::statement('GRANT SELECT ON companies TO sf_maintenance');
    }

    public function down(): void
    {
        Schema::dropIfExists('companies');
    }
};
