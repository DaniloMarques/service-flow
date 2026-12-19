<?php

use App\Support\Database\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// data-model.md 7.5.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('roles', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->uuid('company_id');
            $table->string('key', 30);
            $table->string('name', 60);
            $table->boolean('is_system')->default(true);
            $table->timestampTz('created_at', 6)->useCurrent();
            $table->timestampTz('updated_at', 6)->useCurrent();

            $table->foreign('company_id')->references('id')->on('companies');
            $table->unique(['company_id', 'id']);
            $table->unique(['company_id', 'key']);
        });

        DB::statement("ALTER TABLE roles ADD CONSTRAINT roles_key_check CHECK (\"key\" ~ '^[a-z_]{3,30}\$')");

        Rls::tenantPolicy('roles');
        Rls::grantToApp('roles', ['SELECT', 'INSERT', 'UPDATE', 'DELETE']);
    }

    public function down(): void
    {
        Schema::dropIfExists('roles');
    }
};
