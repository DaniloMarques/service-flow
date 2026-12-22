<?php

use App\Support\Database\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// data-model.md 7.16 (BR-TEC-01 to 04): the technician profile of a user of the company and its simple list of
// specialties. The composite foreign key to company_user proves the user belongs to the company; that the role is `technician` is the
// application's rule . One profile per user, archived ones included (no restoration in the MVP). The profile is archived,
// never deleted; the specialties are a plain list that is replaced as a whole, so they are the one table here that may be deleted from.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('technicians', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->uuid('company_id');
            $table->uuid('user_id');
            $table->string('phone', 20)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestampTz('deleted_at', 6)->nullable();
            $table->timestampTz('created_at', 6)->useCurrent();
            $table->timestampTz('updated_at', 6)->useCurrent();

            $table->foreign('company_id')->references('id')->on('companies');
            $table->foreign(['company_id', 'user_id'])->references(['company_id', 'user_id'])->on('company_user');
            $table->unique(['company_id', 'id']);
            $table->unique(['company_id', 'user_id']);
        });

        DB::statement("ALTER TABLE technicians ADD CONSTRAINT technicians_phone_check CHECK (phone IS NULL OR phone ~ '^[0-9]{8,15}\$')");
        // An archived profile is never active
        DB::statement('ALTER TABLE technicians ADD CONSTRAINT technicians_archived_inactive_check CHECK (deleted_at IS NULL OR NOT is_active)');
        DB::statement('CREATE INDEX technicians_by_status ON technicians (company_id, is_active) WHERE deleted_at IS NULL');

        Schema::create('technician_specialties', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->uuid('company_id');
            $table->uuid('technician_id');
            $table->string('name', 60);

            $table->foreign('company_id')->references('id')->on('companies');
            $table->foreign(['company_id', 'technician_id'])->references(['company_id', 'id'])->on('technicians')->cascadeOnDelete();
        });

        DB::statement('ALTER TABLE technician_specialties ADD CONSTRAINT technician_specialties_name_check CHECK (char_length(btrim(name)) > 0)');
        DB::statement('CREATE UNIQUE INDEX technician_specialties_name_unique ON technician_specialties (company_id, technician_id, lower(name))');

        Rls::tenantPolicy('technicians');
        Rls::grantToApp('technicians', ['SELECT', 'INSERT', 'UPDATE']);
        Rls::tenantPolicy('technician_specialties');
        Rls::grantToApp('technician_specialties', ['SELECT', 'INSERT', 'UPDATE', 'DELETE']);
    }

    public function down(): void
    {
        Schema::dropIfExists('technician_specialties');
        Schema::dropIfExists('technicians');
    }
};
