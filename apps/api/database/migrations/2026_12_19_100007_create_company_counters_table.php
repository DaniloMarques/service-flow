<?php

use App\Support\Database\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// data-model.md 7.7 and 5.1.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('company_counters', function (Blueprint $table): void {
            $table->uuid('company_id');
            $table->string('name', 30);
            $table->bigInteger('last_value')->default(0);
            $table->timestampTz('updated_at', 6)->useCurrent();

            $table->primary(['company_id', 'name']);
            $table->foreign('company_id')->references('id')->on('companies');
        });

        DB::statement("ALTER TABLE company_counters ADD CONSTRAINT company_counters_name_check CHECK (name IN ('work_order', 'quote'))");
        DB::statement('ALTER TABLE company_counters ADD CONSTRAINT company_counters_last_value_check CHECK (last_value >= 0)');

        Rls::tenantPolicy('company_counters');
        Rls::grantToApp('company_counters', ['SELECT', 'INSERT', 'UPDATE']);
    }

    public function down(): void
    {
        Schema::dropIfExists('company_counters');
    }
};
