<?php

use App\Support\Database\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// data-model.md 7.10 to 7.13 (BR-CUS-*). The four tables of the customer: soft delete everywhere (an order will point
// at them), composite foreign keys so the database refuses a contact, address or equipment of another customer or company, a
// unique blind hash of the document that includes the archived rows (BR-CUS-05), and a trigram index for the partial search of
// SCR-14 (pg_trgm is a "trusted" contrib extension: the owner of the database, sf_owner, may create it).
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('CREATE EXTENSION IF NOT EXISTS pg_trgm');

        $this->customers();
        $this->contacts();
        $this->addresses();
        $this->assets();

        // The portal user points at a customer of the same company: the foreign key the MVP left for this migration
        Schema::table('company_user', function (Blueprint $table): void {
            $table->foreign(['company_id', 'customer_id'])->references(['company_id', 'id'])->on('customers');
        });

        foreach (['customers', 'customer_contacts', 'customer_addresses', 'customer_assets'] as $table) {
            Rls::tenantPolicy($table);
            // Soft delete only: the application never issues a DELETE (BR-CUS-13)
            Rls::grantToApp($table, ['SELECT', 'INSERT', 'UPDATE']);
        }
    }

    public function down(): void
    {
        Schema::table('company_user', function (Blueprint $table): void {
            $table->dropForeign(['company_id', 'customer_id']);
        });
        Schema::dropIfExists('customer_assets');
        Schema::dropIfExists('customer_addresses');
        Schema::dropIfExists('customer_contacts');
        Schema::dropIfExists('customers');
    }

    private function customers(): void
    {
        Schema::create('customers', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->uuid('company_id');
            $table->string('type', 10);
            $table->string('name', 200);
            $table->string('trade_name', 200)->nullable();
            $table->text('document_encrypted')->nullable();
            $table->char('document_hash', 64)->nullable();
            $table->smallInteger('document_hash_version')->default(1);
            $table->string('email', 254)->nullable();
            $table->string('phone', 20)->nullable();
            $table->text('internal_notes')->nullable();
            $table->uuid('created_by');
            $table->timestampTz('anonymized_at', 6)->nullable();
            $table->timestampTz('deleted_at', 6)->nullable();
            $table->timestampTz('created_at', 6)->useCurrent();
            $table->timestampTz('updated_at', 6)->useCurrent();

            $table->foreign('company_id')->references('id')->on('companies');
            $table->foreign(['company_id', 'created_by'])->references(['company_id', 'user_id'])->on('company_user');
            $table->unique(['company_id', 'id']);
            $table->index(['company_id', 'created_by']);
        });

        DB::statement("ALTER TABLE customers ADD CONSTRAINT customers_type_check CHECK (type IN ('individual', 'company'))");
        DB::statement('ALTER TABLE customers ADD CONSTRAINT customers_document_pair_check CHECK ((document_encrypted IS NULL) = (document_hash IS NULL))');
        DB::statement('ALTER TABLE customers ADD CONSTRAINT customers_email_check CHECK (email IS NULL OR email = lower(email))');
        DB::statement('ALTER TABLE customers ADD CONSTRAINT customers_contact_check CHECK (email IS NOT NULL OR phone IS NOT NULL)');
        DB::statement("ALTER TABLE customers ADD CONSTRAINT customers_trade_name_check CHECK (type = 'company' OR trade_name IS NULL)");

        // The text the partial search reads: name, trade name, e-mail and phone (digits), lower case. Never the document.
        DB::statement("ALTER TABLE customers ADD COLUMN search_text text GENERATED ALWAYS AS (lower(name || ' ' || coalesce(trade_name, '') || ' ' || coalesce(email, '') || ' ' || coalesce(phone, ''))) STORED");

        // The document is unique per company INCLUDING the archived customers (BR-CUS-05): no WHERE on deleted_at
        DB::statement('CREATE UNIQUE INDEX customers_company_document_hash_unique ON customers (company_id, document_hash) WHERE document_hash IS NOT NULL');
        DB::statement('CREATE INDEX customers_by_name ON customers (company_id, name) WHERE deleted_at IS NULL');
        DB::statement('CREATE INDEX customers_search_trgm ON customers USING gin (search_text gin_trgm_ops)');
    }

    private function contacts(): void
    {
        Schema::create('customer_contacts', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->uuid('company_id');
            $table->uuid('customer_id');
            $table->string('name', 150);
            $table->string('role_title', 100)->nullable();
            $table->string('email', 254)->nullable();
            $table->string('phone', 20)->nullable();
            $table->boolean('is_primary')->default(false);
            $table->timestampTz('deleted_at', 6)->nullable();
            $table->timestampTz('created_at', 6)->useCurrent();
            $table->timestampTz('updated_at', 6)->useCurrent();

            $table->foreign('company_id')->references('id')->on('companies');
            $table->foreign(['company_id', 'customer_id'])->references(['company_id', 'id'])->on('customers');
            $table->unique(['company_id', 'id']);
            // The target of the foreign key of the order: a contact of the order belongs to the customer of the order (BR-CUS-11)
            $table->unique(['company_id', 'customer_id', 'id']);
        });

        DB::statement('ALTER TABLE customer_contacts ADD CONSTRAINT customer_contacts_email_check CHECK (email IS NULL OR email = lower(email))');
        DB::statement('ALTER TABLE customer_contacts ADD CONSTRAINT customer_contacts_reach_check CHECK (email IS NOT NULL OR phone IS NOT NULL)');
        // At most one primary contact per customer among the active ones; "exactly one when there are contacts" is the Action's rule
        DB::statement('CREATE UNIQUE INDEX customer_contacts_one_primary ON customer_contacts (company_id, customer_id) WHERE is_primary AND deleted_at IS NULL');
        DB::statement('CREATE INDEX customer_contacts_by_customer ON customer_contacts (company_id, customer_id) WHERE deleted_at IS NULL');
    }

    private function addresses(): void
    {
        Schema::create('customer_addresses', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->uuid('company_id');
            $table->uuid('customer_id');
            $table->string('label', 60);
            $table->string('street', 200);
            $table->string('number', 20)->nullable();
            $table->string('complement', 100)->nullable();
            $table->string('district', 100)->nullable();
            $table->string('city', 100);
            $table->char('state', 2);
            $table->char('postal_code', 8);
            $table->char('country', 2)->default('BR');
            $table->text('access_notes')->nullable();
            $table->boolean('is_primary')->default(false);
            $table->timestampTz('deleted_at', 6)->nullable();
            $table->timestampTz('created_at', 6)->useCurrent();
            $table->timestampTz('updated_at', 6)->useCurrent();

            $table->foreign('company_id')->references('id')->on('companies');
            $table->foreign(['company_id', 'customer_id'])->references(['company_id', 'id'])->on('customers');
            $table->unique(['company_id', 'id']);
            $table->unique(['company_id', 'customer_id', 'id']);
        });

        DB::statement("ALTER TABLE customer_addresses ADD CONSTRAINT customer_addresses_state_check CHECK (state ~ '^[A-Z]{2}\$')");
        DB::statement("ALTER TABLE customer_addresses ADD CONSTRAINT customer_addresses_postal_code_check CHECK (country <> 'BR' OR postal_code ~ '^[0-9]{8}\$')");
        DB::statement('CREATE UNIQUE INDEX customer_addresses_one_primary ON customer_addresses (company_id, customer_id) WHERE is_primary AND deleted_at IS NULL');
        DB::statement('CREATE INDEX customer_addresses_by_customer ON customer_addresses (company_id, customer_id) WHERE deleted_at IS NULL');
    }

    private function assets(): void
    {
        Schema::create('customer_assets', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->uuid('company_id');
            $table->uuid('customer_id');
            $table->string('asset_type', 100);
            $table->string('brand', 100)->nullable();
            $table->string('model', 100)->nullable();
            $table->string('serial_number', 100)->nullable();
            $table->text('notes')->nullable();
            $table->date('installed_on')->nullable();
            $table->uuid('installation_address_id')->nullable();
            $table->timestampTz('deleted_at', 6)->nullable();
            $table->timestampTz('created_at', 6)->useCurrent();
            $table->timestampTz('updated_at', 6)->useCurrent();

            $table->foreign('company_id')->references('id')->on('companies');
            $table->foreign(['company_id', 'customer_id'])->references(['company_id', 'id'])->on('customers');
            // The installation address is an address of the same customer (MATCH SIMPLE: no check while it is null)
            $table->foreign(['company_id', 'customer_id', 'installation_address_id'])->references(['company_id', 'customer_id', 'id'])->on('customer_addresses');
            $table->unique(['company_id', 'id']);
            $table->unique(['company_id', 'customer_id', 'id']);
            $table->index(['company_id', 'customer_id', 'installation_address_id']);
        });

        // The serial number is unique per customer among the active equipment, whatever its case (BR-CUS-10)
        DB::statement('CREATE UNIQUE INDEX customer_assets_serial_unique ON customer_assets (company_id, customer_id, lower(serial_number)) WHERE serial_number IS NOT NULL AND deleted_at IS NULL');
        DB::statement('CREATE INDEX customer_assets_by_customer ON customer_assets (company_id, customer_id) WHERE deleted_at IS NULL');
    }
};
