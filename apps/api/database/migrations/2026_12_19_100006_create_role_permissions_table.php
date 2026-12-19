<?php

use App\Support\Database\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// data-model.md 7.6.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('role_permissions', function (Blueprint $table): void {
            $table->uuid('company_id');
            $table->uuid('role_id');
            $table->string('permission_code', 100);
            $table->string('scope', 10)->default('all');

            $table->primary(['company_id', 'role_id', 'permission_code']);
            $table->foreign('company_id')->references('id')->on('companies');
            $table->foreign(['company_id', 'role_id'])->references(['company_id', 'id'])->on('roles')->cascadeOnDelete();
            $table->foreign('permission_code')->references('code')->on('permissions');
        });

        DB::statement("ALTER TABLE role_permissions ADD CONSTRAINT role_permissions_scope_check CHECK (scope IN ('all', 'own', 'portal'))");

        Rls::tenantPolicy('role_permissions');
        Rls::grantToApp('role_permissions', ['SELECT', 'INSERT', 'UPDATE', 'DELETE']);
    }

    public function down(): void
    {
        Schema::dropIfExists('role_permissions');
    }
};
