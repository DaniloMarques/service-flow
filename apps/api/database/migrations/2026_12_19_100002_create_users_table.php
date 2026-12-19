<?php

use App\Support\Database\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// data-model.md 7.2 and 7.25. Global tables (no company_id, no RLS), listed in data-model.md 4.2.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('users', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->string('email', 254)->unique();
            $table->string('name', 150);
            $table->string('password', 255);
            $table->timestampTz('email_verified_at', 6)->nullable();
            $table->string('remember_token', 100)->nullable();
            $table->timestampTz('password_changed_at', 6)->nullable();
            $table->timestampTz('last_login_at', 6)->nullable();
            $table->timestampTz('created_at', 6)->useCurrent();
            $table->timestampTz('updated_at', 6)->useCurrent();
        });

        DB::statement('ALTER TABLE users ADD CONSTRAINT users_email_lowercase_check CHECK (email = lower(email))');

        // Users are never deleted in v1 (BR-USR-06): the link is deactivated instead.
        Rls::grantToApp('users', ['SELECT', 'INSERT', 'UPDATE']);

        Schema::create('password_reset_tokens', function (Blueprint $table): void {
            $table->string('email', 254)->primary();
            $table->string('token');
            $table->timestampTz('created_at', 6)->nullable();
        });

        Rls::grantToApp('password_reset_tokens', ['SELECT', 'INSERT', 'UPDATE', 'DELETE']);
    }

    public function down(): void
    {
        Schema::dropIfExists('password_reset_tokens');
        Schema::dropIfExists('users');
    }
};
