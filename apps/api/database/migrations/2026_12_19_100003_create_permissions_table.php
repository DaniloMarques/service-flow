<?php

use App\Support\Database\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// data-model.md 7.4. Global catalog, read-only for the application (multi-tenancy.md 3.4).
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('permissions', function (Blueprint $table): void {
            $table->string('code', 100)->primary();
            $table->string('module', 40);
            $table->string('phase', 2);
            $table->string('description_key', 120);
        });

        DB::statement("ALTER TABLE permissions ADD CONSTRAINT permissions_phase_check CHECK (phase IN ('F4', 'F5', 'F6'))");

        Rls::grantToApp('permissions', ['SELECT']);
    }

    public function down(): void
    {
        Schema::dropIfExists('permissions');
    }
};
