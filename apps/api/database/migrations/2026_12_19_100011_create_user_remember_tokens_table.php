<?php

use App\Support\Database\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// Global table (an account is global), one row per remembered device.
// expires_at = issued_at + 30 days is enforced by a CHECK; the recaller never renews it.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('user_remember_tokens', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->foreignUuid('user_id')->constrained('users')->cascadeOnDelete();
            $table->char('token_hash', 64);
            $table->timestampTz('issued_at', 6);
            $table->timestampTz('expires_at', 6);
            $table->timestampTz('last_used_at', 6)->nullable();
            $table->timestampTz('created_at', 6)->useCurrent();

            $table->index('user_id');
            $table->index('expires_at');
        });

        DB::statement("ALTER TABLE user_remember_tokens ADD CONSTRAINT user_remember_tokens_lifetime_check CHECK (expires_at > issued_at AND expires_at <= issued_at + interval '30 days')");

        Rls::grantToApp('user_remember_tokens', ['SELECT', 'INSERT', 'UPDATE', 'DELETE']);
    }

    public function down(): void
    {
        Schema::dropIfExists('user_remember_tokens');
    }
};
