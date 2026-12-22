<?php

use App\Support\Database\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// data-model.md 7.14 and 7.15 (BR-SVC-01 to 05): the service catalog. Soft delete on both tables (an order will point at a
// service and keeps showing its name once it is archived), a composite foreign key so the database refuses a service whose category is
// of another company, and the unique names per company among the active rows, whatever the case. No DELETE privilege: only archiving.
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('service_categories', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->uuid('company_id');
            $table->string('name', 100);
            $table->integer('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestampTz('deleted_at', 6)->nullable();
            $table->timestampTz('created_at', 6)->useCurrent();
            $table->timestampTz('updated_at', 6)->useCurrent();

            $table->foreign('company_id')->references('id')->on('companies');
            $table->unique(['company_id', 'id']);
        });

        DB::statement('ALTER TABLE service_categories ADD CONSTRAINT service_categories_name_check CHECK (char_length(btrim(name)) > 0)');
        DB::statement('ALTER TABLE service_categories ADD CONSTRAINT service_categories_sort_order_check CHECK (sort_order BETWEEN 0 AND 100000)');
        DB::statement('CREATE UNIQUE INDEX service_categories_name_unique ON service_categories (company_id, lower(name)) WHERE deleted_at IS NULL');

        Schema::create('services', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->uuid('company_id');
            $table->uuid('category_id');
            $table->string('name', 150);
            $table->text('description')->nullable();
            $table->smallInteger('estimated_duration_minutes')->default(60);
            $table->decimal('reference_price', 12, 2)->nullable();
            $table->text('instructions')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestampTz('deleted_at', 6)->nullable();
            $table->timestampTz('created_at', 6)->useCurrent();
            $table->timestampTz('updated_at', 6)->useCurrent();

            $table->foreign('company_id')->references('id')->on('companies');
            $table->foreign(['company_id', 'category_id'])->references(['company_id', 'id'])->on('service_categories');
            // The target of the foreign key of the order (BR-SVC-03: an active service is the application's rule)
            $table->unique(['company_id', 'id']);
        });

        DB::statement('ALTER TABLE services ADD CONSTRAINT services_name_check CHECK (char_length(btrim(name)) > 0)');
        DB::statement('ALTER TABLE services ADD CONSTRAINT services_duration_check CHECK (estimated_duration_minutes BETWEEN 5 AND 1440)');
        DB::statement('ALTER TABLE services ADD CONSTRAINT services_reference_price_check CHECK (reference_price IS NULL OR reference_price >= 0)');
        DB::statement('CREATE UNIQUE INDEX services_name_unique ON services (company_id, lower(name)) WHERE deleted_at IS NULL');
        DB::statement('CREATE INDEX services_by_category ON services (company_id, category_id) WHERE deleted_at IS NULL');

        foreach (['service_categories', 'services'] as $table) {
            Rls::tenantPolicy($table);
            Rls::grantToApp($table, ['SELECT', 'INSERT', 'UPDATE']);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('services');
        Schema::dropIfExists('service_categories');
    }
};
