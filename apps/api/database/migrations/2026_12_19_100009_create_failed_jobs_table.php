<?php

use App\Support\Database\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// data-model.md 7.25. Global operational table of Laravel (the payload carries company_id).
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('failed_jobs', function (Blueprint $table): void {
            $table->id();
            $table->string('uuid')->unique();
            $table->text('connection');
            $table->text('queue');
            $table->longText('payload');
            $table->longText('exception');
            $table->timestampTz('failed_at', 6)->useCurrent();
        });

        Rls::grantToApp('failed_jobs', ['SELECT', 'INSERT', 'DELETE']);
        DB::statement('GRANT USAGE, SELECT ON SEQUENCE failed_jobs_id_seq TO sf_app');
    }

    public function down(): void
    {
        Schema::dropIfExists('failed_jobs');
    }
};
