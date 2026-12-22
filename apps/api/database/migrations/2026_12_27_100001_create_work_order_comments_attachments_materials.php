<?php

use App\Support\Database\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// data-model.md 7.21 to 7.23, 5.3, 6.4 (BR-WO-31, BR-WO-40 to BR-WO-44): the comments, the attachments and
// the materials of an order.
//
// Composite foreign keys keep every row inside the company and inside the order. A closed or cancelled order is read only (BR-WO-31): the
// application answers 409 in every write, and a trigger refuses the insert (and the change of a material) under a terminal order, so a bug of
// the application cannot write a child row there. `sf_maintenance` is the one exception, like in `work_orders` (the anonymization of the
// a future version). The comments never change (append-only, BR-WO-41). An attachment is never deleted by the application except the one that was never
// confirmed (the cleanup of 24 hours, BR-WO-42): the trigger below refuses any other `DELETE`. Everything else is soft delete.
return new class extends Migration
{
    public function up(): void
    {
        $this->functions();
        $this->comments();
        $this->attachments();
        $this->materials();

        foreach (['work_order_comments', 'work_order_attachments', 'work_order_materials'] as $table) {
            Rls::tenantPolicy($table);
            // The cleanup finds the companies that have rows to clean (a SECURITY DEFINER function owned by sf_maintenance, see `discovery`)
            DB::statement("GRANT SELECT ON $table TO sf_maintenance");
        }

        Rls::grantToApp('work_order_comments', ['SELECT', 'INSERT']);
        // The only DELETE of the three: the attachment that was never confirmed (the trigger refuses every other)
        Rls::grantToApp('work_order_attachments', ['SELECT', 'INSERT', 'UPDATE', 'DELETE']);
        Rls::grantToApp('work_order_materials', ['SELECT', 'INSERT', 'UPDATE']);

        $this->discovery();
    }

    public function down(): void
    {
        DB::unprepared('SET ROLE sf_maintenance; DROP FUNCTION IF EXISTS attachment_cleanup_companies(timestamptz, timestamptz); RESET ROLE');
        Schema::dropIfExists('work_order_materials');
        Schema::dropIfExists('work_order_attachments');
        Schema::dropIfExists('work_order_comments');
        DB::statement('DROP FUNCTION IF EXISTS forbid_attachment_delete()');
        DB::statement('DROP FUNCTION IF EXISTS forbid_child_write_of_terminal_work_order()');
    }

    private function functions(): void
    {
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION forbid_child_write_of_terminal_work_order() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                parent_status text;
            BEGIN
                IF session_user = 'sf_maintenance' THEN
                    RETURN NEW;
                END IF;
                SELECT status INTO parent_status FROM work_orders WHERE company_id = NEW.company_id AND id = NEW.work_order_id;
                IF parent_status IN ('closed', 'cancelled') THEN
                    RAISE EXCEPTION 'work order % is % and read only', NEW.work_order_id, parent_status
                        USING ERRCODE = 'restrict_violation';
                END IF;
                RETURN NEW;
            END
            $$
            SQL);

        // Only an attachment that was never confirmed may be deleted (the cleanup of BR-WO-42); a confirmed one is soft deleted
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION forbid_attachment_delete() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF OLD.status = 'pending' AND OLD.confirmed_at IS NULL AND OLD.deleted_at IS NULL THEN
                    RETURN OLD;
                END IF;
                RAISE EXCEPTION 'attachment % cannot be deleted, only the one never confirmed', OLD.id
                    USING ERRCODE = 'restrict_violation';
            END
            $$
            SQL);
    }

    private function comments(): void
    {
        Schema::create('work_order_comments', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->uuid('company_id');
            $table->uuid('work_order_id');
            $table->uuid('author_user_id');
            $table->text('body');
            $table->string('visibility', 10)->default('internal');
            $table->timestampTz('created_at', 6)->useCurrent();

            $table->foreign('company_id')->references('id')->on('companies');
            $table->foreign(['company_id', 'work_order_id'])->references(['company_id', 'id'])->on('work_orders');
            $table->foreign(['company_id', 'author_user_id'])->references(['company_id', 'user_id'])->on('company_user');
            $table->unique(['company_id', 'id']);
        });

        DB::statement('ALTER TABLE work_order_comments ADD CONSTRAINT work_order_comments_body_check CHECK (char_length(body) BETWEEN 1 AND 5000)');
        DB::statement("ALTER TABLE work_order_comments ADD CONSTRAINT work_order_comments_visibility_check CHECK (visibility IN ('internal','customer'))");
        DB::statement('CREATE INDEX work_order_comments_by_order ON work_order_comments (company_id, work_order_id, created_at, id)');
        DB::statement('CREATE TRIGGER work_order_comments_append_only BEFORE UPDATE OR DELETE ON work_order_comments FOR EACH ROW EXECUTE FUNCTION forbid_append_only_change()');
        DB::statement('CREATE TRIGGER work_order_comments_terminal_read_only BEFORE INSERT ON work_order_comments FOR EACH ROW EXECUTE FUNCTION forbid_child_write_of_terminal_work_order()');
    }

    private function attachments(): void
    {
        Schema::create('work_order_attachments', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->uuid('company_id');
            $table->uuid('work_order_id');
            $table->uuid('uploaded_by');
            $table->string('original_filename', 255);
            $table->string('content_type', 100);
            $table->bigInteger('declared_size_bytes');
            $table->bigInteger('verified_size_bytes')->nullable();
            $table->string('storage_key', 512);
            $table->string('status', 10)->default('pending');
            $table->timestampTz('confirmed_at', 6)->nullable();
            $table->string('rejection_reason', 30)->nullable();
            // The ETag of the object as it was when the verification read it: the delivery compares it with the storage
            $table->string('verified_etag', 100)->nullable();
            $table->string('visibility', 10)->default('internal');
            $table->timestampTz('created_at', 6)->useCurrent();
            $table->timestampTz('deleted_at', 6)->nullable();
            $table->uuid('deleted_by')->nullable();
            // Set when the object of a removed attachment is gone from the bucket; until then the cleanup keeps looking for it
            $table->timestampTz('object_removed_at', 6)->nullable();

            $table->foreign('company_id')->references('id')->on('companies');
            $table->foreign(['company_id', 'work_order_id'])->references(['company_id', 'id'])->on('work_orders');
            $table->foreign(['company_id', 'uploaded_by'])->references(['company_id', 'user_id'])->on('company_user');
            $table->foreign(['company_id', 'deleted_by'])->references(['company_id', 'user_id'])->on('company_user');
            $table->unique(['company_id', 'id']);
            $table->unique('storage_key');
        });

        DB::statement("ALTER TABLE work_order_attachments ADD CONSTRAINT work_order_attachments_content_type_check CHECK (content_type IN ('image/jpeg','image/png','image/webp','application/pdf'))");
        DB::statement('ALTER TABLE work_order_attachments ADD CONSTRAINT work_order_attachments_size_check CHECK (declared_size_bytes BETWEEN 1 AND 10485760)');
        DB::statement("ALTER TABLE work_order_attachments ADD CONSTRAINT work_order_attachments_status_check CHECK (status IN ('pending','available','rejected'))");
        DB::statement("ALTER TABLE work_order_attachments ADD CONSTRAINT work_order_attachments_rejection_check CHECK (rejection_reason IS NULL OR rejection_reason IN ('invalid_type','size_mismatch','too_large','signature_mismatch'))");
        DB::statement("ALTER TABLE work_order_attachments ADD CONSTRAINT work_order_attachments_visibility_check CHECK (visibility IN ('internal','customer'))");
        DB::statement("ALTER TABLE work_order_attachments ADD CONSTRAINT work_order_attachments_rejected_has_reason_check CHECK ((status = 'rejected') = (rejection_reason IS NOT NULL))");
        // An available attachment was confirmed, measured and sealed: without the three, the delivery could not tell it from a swapped object
        DB::statement("ALTER TABLE work_order_attachments ADD CONSTRAINT work_order_attachments_available_check CHECK (status <> 'available' OR (confirmed_at IS NOT NULL AND verified_size_bytes IS NOT NULL AND verified_etag IS NOT NULL))");
        DB::statement('ALTER TABLE work_order_attachments ADD CONSTRAINT work_order_attachments_deleted_by_check CHECK ((deleted_at IS NULL) = (deleted_by IS NULL))');

        DB::statement('CREATE INDEX work_order_attachments_by_order ON work_order_attachments (company_id, work_order_id, created_at, id) WHERE deleted_at IS NULL');
        // The cleanup of the ones that were never confirmed (24 hours) and the one that finds the ones stuck in verification
        DB::statement("CREATE INDEX work_order_attachments_stale_pending ON work_order_attachments (created_at) WHERE status = 'pending' AND confirmed_at IS NULL");
        DB::statement('CREATE INDEX work_order_attachments_object_left ON work_order_attachments (company_id) WHERE deleted_at IS NOT NULL AND object_removed_at IS NULL');
        DB::statement("CREATE INDEX work_order_attachments_stuck_verifying ON work_order_attachments (confirmed_at) WHERE status = 'pending' AND confirmed_at IS NOT NULL AND deleted_at IS NULL");

        DB::statement("CREATE TRIGGER work_order_attachments_immutable_columns BEFORE UPDATE ON work_order_attachments FOR EACH ROW EXECUTE FUNCTION forbid_column_update('id','company_id','work_order_id','uploaded_by','original_filename','content_type','declared_size_bytes','storage_key','created_at')");
        DB::statement('CREATE TRIGGER work_order_attachments_delete_only_unconfirmed BEFORE DELETE ON work_order_attachments FOR EACH ROW EXECUTE FUNCTION forbid_attachment_delete()');
        DB::statement('CREATE TRIGGER work_order_attachments_terminal_read_only BEFORE INSERT ON work_order_attachments FOR EACH ROW EXECUTE FUNCTION forbid_child_write_of_terminal_work_order()');
    }

    private function materials(): void
    {
        Schema::create('work_order_materials', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->uuid('company_id');
            $table->uuid('work_order_id');
            $table->string('description', 255);
            $table->decimal('quantity', 10, 3);
            $table->string('unit', 20)->nullable();
            $table->decimal('unit_cost', 12, 2)->nullable();
            $table->uuid('created_by');
            $table->timestampTz('created_at', 6)->useCurrent();
            $table->timestampTz('updated_at', 6)->useCurrent();
            $table->timestampTz('deleted_at', 6)->nullable();

            $table->foreign('company_id')->references('id')->on('companies');
            $table->foreign(['company_id', 'work_order_id'])->references(['company_id', 'id'])->on('work_orders');
            $table->foreign(['company_id', 'created_by'])->references(['company_id', 'user_id'])->on('company_user');
            $table->unique(['company_id', 'id']);
        });

        // The cost of the line is the database's own arithmetic: `round` of a numeric is half away from zero, which is half up for the values that are allowed (1.3)
        DB::statement('ALTER TABLE work_order_materials ADD COLUMN line_cost numeric(12,2) GENERATED ALWAYS AS (round(quantity * unit_cost, 2)) STORED');
        DB::statement('ALTER TABLE work_order_materials ADD CONSTRAINT work_order_materials_quantity_check CHECK (quantity > 0)');
        DB::statement('ALTER TABLE work_order_materials ADD CONSTRAINT work_order_materials_unit_cost_check CHECK (unit_cost IS NULL OR unit_cost >= 0)');
        DB::statement('ALTER TABLE work_order_materials ADD CONSTRAINT work_order_materials_description_check CHECK (char_length(description) BETWEEN 1 AND 255)');
        DB::statement('CREATE INDEX work_order_materials_by_order ON work_order_materials (company_id, work_order_id, created_at, id) WHERE deleted_at IS NULL');

        DB::statement("CREATE TRIGGER work_order_materials_immutable_columns BEFORE UPDATE ON work_order_materials FOR EACH ROW EXECUTE FUNCTION forbid_column_update('id','company_id','work_order_id','created_by','created_at')");
        DB::statement('CREATE TRIGGER work_order_materials_terminal_read_only BEFORE INSERT OR UPDATE ON work_order_materials FOR EACH ROW EXECUTE FUNCTION forbid_child_write_of_terminal_work_order()');
    }

    /**
     * The cleanup of the attachments (BR-WO-42) runs for ONE company at a time, inside its context. To know which companies have something to clean
     * without seeing the rows of any of them, the command asks this function: it returns the ids of the companies that have an attachment never
     * confirmed since `p_unconfirmed_before`, one stuck in the verification since `p_stuck_before`, or one removed whose object may still be in the bucket (`object_removed_at` empty). Ids only, no row.
     */
    private function discovery(): void
    {
        DB::unprepared('SET ROLE sf_maintenance; DROP FUNCTION IF EXISTS attachment_cleanup_companies(timestamptz, timestamptz); RESET ROLE');
        DB::unprepared(<<<'SQL'
            CREATE FUNCTION attachment_cleanup_companies(p_unconfirmed_before timestamptz, p_stuck_before timestamptz)
            RETURNS TABLE (company_id uuid)
            LANGUAGE sql STABLE SECURITY DEFINER SET search_path = pg_catalog, public
            AS $$
                SELECT DISTINCT a.company_id FROM work_order_attachments a
                WHERE (a.status = 'pending' AND a.confirmed_at IS NULL AND a.created_at < p_unconfirmed_before)
                   OR (a.status = 'pending' AND a.confirmed_at IS NOT NULL AND a.deleted_at IS NULL AND a.confirmed_at < p_stuck_before)
                   OR (a.deleted_at IS NOT NULL AND a.object_removed_at IS NULL)
            $$;
            REVOKE ALL ON FUNCTION attachment_cleanup_companies(timestamptz, timestamptz) FROM PUBLIC;
            GRANT EXECUTE ON FUNCTION attachment_cleanup_companies(timestamptz, timestamptz) TO sf_app;
            GRANT CREATE ON SCHEMA public TO sf_maintenance;
            ALTER FUNCTION attachment_cleanup_companies(timestamptz, timestamptz) OWNER TO sf_maintenance;
            REVOKE CREATE ON SCHEMA public FROM sf_maintenance;
            SQL);
    }
};
