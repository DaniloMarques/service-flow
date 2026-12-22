<?php

use App\Support\Database\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// data-model.md 7.24 (BR-NOT-01/04/05/06/07/11): the minimum outbox for the invitation e-mail. The framework's
// own `notifications` table (database channel) is not used: this one has its own shape. The row is written in the transaction
// of the fact it announces and the job is dispatched after the commit. a future version widens the types, not the structure.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notifications', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->uuid('company_id');
            $table->string('type', 60);
            $table->string('channel', 10)->default('email');
            $table->string('recipient_email', 254);
            $table->uuid('recipient_user_id')->nullable();
            $table->string('subject_type', 40)->nullable();
            $table->uuid('subject_id')->nullable();
            $table->string('locale', 10);
            $table->char('dedup_key', 64);
            $table->string('status', 10)->default('queued');
            $table->string('provider', 30)->nullable();
            $table->smallInteger('attempts')->default(0);
            $table->timestampTz('next_attempt_at', 6)->nullable();
            $table->timestampTz('sent_at', 6)->nullable();
            $table->text('last_error')->nullable();
            $table->timestampTz('created_at', 6)->useCurrent();
            $table->timestampTz('updated_at', 6)->useCurrent();

            $table->foreign('company_id')->references('id')->on('companies');
            $table->foreign(['company_id', 'recipient_user_id'])->references(['company_id', 'user_id'])->on('company_user');
            $table->unique(['company_id', 'id']);
            // A job that runs twice, or a second dispatch of the same fact, finds its own row instead of making another (BR-NOT-07).
            $table->unique(['company_id', 'dedup_key']);
            $table->index(['company_id', 'recipient_user_id']);
            $table->index('created_at');
        });

        DB::statement("ALTER TABLE notifications ADD CONSTRAINT notifications_channel_check CHECK (channel IN ('email'))");
        DB::statement("ALTER TABLE notifications ADD CONSTRAINT notifications_status_check CHECK (status IN ('queued', 'sending', 'sent', 'retrying', 'failed', 'skipped', 'cancelled'))");
        DB::statement('CREATE INDEX notifications_by_subject ON notifications (company_id, subject_type, subject_id, created_at DESC)');
        DB::statement('CREATE INDEX notifications_by_company_created ON notifications (company_id, created_at DESC)');

        Rls::tenantPolicy('notifications');
        // No DELETE: the 180 day retention of the recipient address is a job of a future version (BR-NOT-10).
        Rls::grantToApp('notifications', ['SELECT', 'INSERT', 'UPDATE']);

        Schema::create('notification_attempts', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->uuid('company_id');
            $table->uuid('notification_id');
            $table->timestampTz('attempted_at', 6)->useCurrent();
            $table->string('outcome', 10);
            $table->text('error')->nullable();

            $table->foreign('company_id')->references('id')->on('companies');
            $table->foreign(['company_id', 'notification_id'])->references(['company_id', 'id'])->on('notifications')->cascadeOnDelete();
            $table->unique(['company_id', 'id']);
            $table->index(['company_id', 'notification_id', 'attempted_at']);
        });

        DB::statement("ALTER TABLE notification_attempts ADD CONSTRAINT notification_attempts_outcome_check CHECK (outcome IN ('sent', 'retryable', 'permanent'))");

        Rls::tenantPolicy('notification_attempts');
        Rls::grantToApp('notification_attempts', ['SELECT', 'INSERT']);
    }

    public function down(): void
    {
        Schema::dropIfExists('notification_attempts');
        Schema::dropIfExists('notifications');
    }
};
