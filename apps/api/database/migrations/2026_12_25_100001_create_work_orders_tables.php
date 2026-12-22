<?php

use App\Support\Database\Rls;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// data-model.md 7.17 to 7.19, 5.1, 5.6, 6.2 and 6.4 (BR-WO-*): the work order, the intervals of
// assignment and the status history.
//
// Composite foreign keys keep every reference inside the company, and the contact, the address and the equipment inside the CUSTOMER of
// the order (the targets `UNIQUE (company_id, customer_id, id)` were made by the customers migration). A foreign key does not look at
// `deleted_at`: that the contact, address, equipment and service are not archived is the Action's rule. Nothing here is ever deleted
// (BR-CUS-13): the references are NO ACTION and sf_app has no DELETE.
//
// The coherence of the state (data-model.md 7.17) is checked by the database too, so that the workflow cannot write an impossible
// row even with a bug: waiting needs a reason, completed and closed need a result, scheduled needs a technician and a date, a technician
// exists from `assigned` on. `work_order_status_history` carries the 18 permitted transitions of 6.2 as a CHECK and is append-only.
return new class extends Migration
{
    private const OPEN_STATUSES = "'open','assigned','scheduled','in_progress','waiting'";

    public function up(): void
    {
        $this->functions();
        $this->workOrders();
        $this->assignments();
        $this->statusHistory();

        foreach (['work_orders', 'work_order_assignments', 'work_order_status_history'] as $table) {
            Rls::tenantPolicy($table);
            // Retention and anonymization jobs (later phases) read them as sf_maintenance
            DB::statement("GRANT SELECT ON $table TO sf_maintenance");
        }
        // No DELETE anywhere. The history only grows; the assignment is closed (UPDATE), never rewritten (trigger).
        Rls::grantToApp('work_orders', ['SELECT', 'INSERT', 'UPDATE']);
        Rls::grantToApp('work_order_assignments', ['SELECT', 'INSERT', 'UPDATE']);
        Rls::grantToApp('work_order_status_history', ['SELECT', 'INSERT']);
    }

    public function down(): void
    {
        Schema::dropIfExists('work_order_status_history');
        Schema::dropIfExists('work_order_assignments');
        Schema::dropIfExists('work_orders');
        DB::statement('DROP FUNCTION IF EXISTS forbid_update_of_terminal_work_order()');
        DB::statement('DROP FUNCTION IF EXISTS forbid_column_update()');
    }

    private function functions(): void
    {
        // Refuses a change of the columns named in the trigger arguments (BR-WO-30: number, origin and authorship never change)
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION forbid_column_update() RETURNS trigger
            LANGUAGE plpgsql AS $$
            DECLARE
                col text;
            BEGIN
                FOREACH col IN ARRAY TG_ARGV LOOP
                    IF (to_jsonb(NEW) -> col) IS DISTINCT FROM (to_jsonb(OLD) -> col) THEN
                        RAISE EXCEPTION 'column %.% cannot be changed', TG_TABLE_NAME, col
                            USING ERRCODE = 'restrict_violation';
                    END IF;
                END LOOP;
                RETURN NEW;
            END
            $$
            SQL);

        // A closed or cancelled order is read only (BR-WO-31, 6.4); the retention and anonymization role is the one exception
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION forbid_update_of_terminal_work_order() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF OLD.status IN ('closed', 'cancelled') AND session_user <> 'sf_maintenance' THEN
                    RAISE EXCEPTION 'work order % is % and read only', OLD.id, OLD.status
                        USING ERRCODE = 'restrict_violation';
                END IF;
                RETURN NEW;
            END
            $$
            SQL);
    }

    private function workOrders(): void
    {
        $open = self::OPEN_STATUSES;

        Schema::create('work_orders', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->uuid('company_id');
            $table->bigInteger('number_seq');
            $table->smallInteger('number_year');
            $table->uuid('customer_id');
            $table->uuid('address_id');
            $table->uuid('contact_id')->nullable();
            $table->uuid('asset_id')->nullable();
            $table->uuid('service_id');
            $table->uuid('technician_id')->nullable();
            $table->string('status', 20)->default('open');
            $table->timestampTz('status_changed_at', 6)->useCurrent();
            $table->string('priority', 10)->default('normal');
            $table->string('source', 10)->default('staff');
            $table->text('description');
            $table->smallInteger('estimated_duration_minutes');
            $table->timestampTz('due_at', 6)->nullable();
            $table->timestampTz('scheduled_at', 6)->nullable();
            $table->string('waiting_reason', 20)->nullable();
            $table->text('waiting_note')->nullable();
            $table->text('result_summary')->nullable();
            $table->string('outcome', 20)->nullable();
            $table->timestampTz('first_started_at', 6)->nullable();
            $table->timestampTz('completed_at', 6)->nullable();
            $table->timestampTz('closed_at', 6)->nullable();
            $table->timestampTz('cancelled_at', 6)->nullable();
            $table->uuid('created_by');
            $table->uuid('closed_by')->nullable();
            $table->uuid('cancelled_by')->nullable();
            $table->integer('reopen_count')->default(0);
            $table->integer('reschedule_count')->default(0);
            $table->timestampTz('created_at', 6)->useCurrent();
            $table->timestampTz('updated_at', 6)->useCurrent();

            $table->foreign('company_id')->references('id')->on('companies');
            $table->foreign(['company_id', 'customer_id'])->references(['company_id', 'id'])->on('customers');
            // The address, contact and equipment belong to the customer of the order (BR-CUS-11, BR-TEN-05). MATCH SIMPLE: a null contact or asset is not checked.
            $table->foreign(['company_id', 'customer_id', 'address_id'])->references(['company_id', 'customer_id', 'id'])->on('customer_addresses');
            $table->foreign(['company_id', 'customer_id', 'contact_id'])->references(['company_id', 'customer_id', 'id'])->on('customer_contacts');
            $table->foreign(['company_id', 'customer_id', 'asset_id'])->references(['company_id', 'customer_id', 'id'])->on('customer_assets');
            $table->foreign(['company_id', 'service_id'])->references(['company_id', 'id'])->on('services');
            $table->foreign(['company_id', 'technician_id'])->references(['company_id', 'id'])->on('technicians');
            $table->foreign(['company_id', 'created_by'])->references(['company_id', 'user_id'])->on('company_user');
            $table->foreign(['company_id', 'closed_by'])->references(['company_id', 'user_id'])->on('company_user');
            $table->foreign(['company_id', 'cancelled_by'])->references(['company_id', 'user_id'])->on('company_user');

            $table->unique(['company_id', 'id']);
            $table->unique(['company_id', 'number_seq']);
        });

        // 5.1: the number is generated; above 999999 the suffix grows (lpad alone would truncate and collide)
        DB::statement(<<<'SQL'
            ALTER TABLE work_orders ADD COLUMN number varchar(32) GENERATED ALWAYS AS (
                'OS-' || number_year::text || '-' ||
                CASE WHEN number_seq > 999999 THEN number_seq::text ELSE lpad(number_seq::text, 6, '0') END
            ) STORED
            SQL);
        DB::statement("ALTER TABLE work_orders ADD COLUMN priority_weight smallint GENERATED ALWAYS AS (CASE priority WHEN 'low' THEN 1 WHEN 'normal' THEN 2 WHEN 'high' THEN 3 ELSE 4 END) STORED");
        DB::statement('ALTER TABLE work_orders ADD CONSTRAINT work_orders_company_number_unique UNIQUE (company_id, number)');

        DB::statement("ALTER TABLE work_orders ADD CONSTRAINT work_orders_status_check CHECK (status IN ('open','assigned','scheduled','in_progress','waiting','completed','closed','cancelled'))");
        DB::statement("ALTER TABLE work_orders ADD CONSTRAINT work_orders_priority_check CHECK (priority IN ('low','normal','high','urgent'))");
        DB::statement("ALTER TABLE work_orders ADD CONSTRAINT work_orders_source_check CHECK (source IN ('staff','portal'))");
        DB::statement('ALTER TABLE work_orders ADD CONSTRAINT work_orders_description_check CHECK (char_length(description) BETWEEN 10 AND 5000)');
        DB::statement('ALTER TABLE work_orders ADD CONSTRAINT work_orders_duration_check CHECK (estimated_duration_minutes BETWEEN 5 AND 1440)');
        DB::statement('ALTER TABLE work_orders ADD CONSTRAINT work_orders_due_at_check CHECK (due_at IS NULL OR due_at >= created_at)');
        DB::statement("ALTER TABLE work_orders ADD CONSTRAINT work_orders_waiting_reason_check CHECK (waiting_reason IS NULL OR waiting_reason IN ('awaiting_customer','awaiting_parts','awaiting_access','awaiting_approval','other'))");
        DB::statement("ALTER TABLE work_orders ADD CONSTRAINT work_orders_outcome_check CHECK (outcome IS NULL OR outcome IN ('resolved','partially_resolved','unresolved'))");

        // Coherence of the state (7.17)
        DB::statement("ALTER TABLE work_orders ADD CONSTRAINT work_orders_waiting_needs_reason_check CHECK (status <> 'waiting' OR waiting_reason IS NOT NULL)");
        DB::statement("ALTER TABLE work_orders ADD CONSTRAINT work_orders_result_check CHECK (status NOT IN ('completed','closed') OR (outcome IS NOT NULL AND char_length(result_summary) >= 10))");
        DB::statement("ALTER TABLE work_orders ADD CONSTRAINT work_orders_closed_at_check CHECK ((status = 'closed') = (closed_at IS NOT NULL))");
        DB::statement("ALTER TABLE work_orders ADD CONSTRAINT work_orders_cancelled_at_check CHECK ((status = 'cancelled') = (cancelled_at IS NOT NULL))");
        DB::statement("ALTER TABLE work_orders ADD CONSTRAINT work_orders_scheduled_check CHECK (status <> 'scheduled' OR (scheduled_at IS NOT NULL AND technician_id IS NOT NULL))");
        // A cancelled order keeps the technician it had and has none when it was cancelled in `open`: it is outside both rules
        DB::statement("ALTER TABLE work_orders ADD CONSTRAINT work_orders_technician_check CHECK (status NOT IN ('assigned','scheduled','in_progress','waiting','completed','closed') OR technician_id IS NOT NULL)");
        DB::statement("ALTER TABLE work_orders ADD CONSTRAINT work_orders_open_without_technician_check CHECK (status <> 'open' OR technician_id IS NULL)");

        DB::statement("CREATE TRIGGER work_orders_immutable_columns BEFORE UPDATE ON work_orders FOR EACH ROW EXECUTE FUNCTION forbid_column_update('company_id','number_seq','number_year','source','created_by','created_at')");
        DB::statement('CREATE TRIGGER work_orders_terminal_read_only BEFORE UPDATE ON work_orders FOR EACH ROW EXECUTE FUNCTION forbid_update_of_terminal_work_order()');

        // Indexes of 7.17 (the two UNIQUE of the numbering are above). Partial ones use literals only: a predicate with now() is not allowed.
        DB::statement('CREATE INDEX work_orders_by_status ON work_orders (company_id, status, number_seq DESC)');
        DB::statement('CREATE INDEX work_orders_by_technician ON work_orders (company_id, technician_id, status, scheduled_at) WHERE technician_id IS NOT NULL');
        DB::statement('CREATE INDEX work_orders_by_customer ON work_orders (company_id, customer_id, number_seq DESC)');
        DB::statement('CREATE INDEX work_orders_by_priority ON work_orders (company_id, priority_weight DESC, number_seq DESC)');
        DB::statement("CREATE INDEX work_orders_open_by_due_at ON work_orders (company_id, due_at) WHERE due_at IS NOT NULL AND status IN ($open)");
        DB::statement("CREATE INDEX work_orders_open_without_due_at ON work_orders (company_id, status) WHERE due_at IS NULL AND status IN ($open)");
        DB::statement('CREATE INDEX work_orders_by_scheduled_at ON work_orders (company_id, scheduled_at) WHERE scheduled_at IS NOT NULL');
        DB::statement('CREATE INDEX work_orders_by_completed_at ON work_orders (company_id, completed_at) WHERE completed_at IS NOT NULL');
        // The foreign keys that no index above leads with: the check of a delete in the parent table (never done here, but the planner reads them)
        DB::statement('CREATE INDEX work_orders_by_service ON work_orders (company_id, service_id)');
    }

    private function assignments(): void
    {
        Schema::create('work_order_assignments', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->uuid('company_id');
            $table->uuid('work_order_id');
            $table->uuid('technician_id');
            $table->timestampTz('assigned_at', 6);
            $table->uuid('assigned_by');
            $table->timestampTz('unassigned_at', 6)->nullable();
            $table->uuid('unassigned_by')->nullable();
            $table->text('end_reason')->nullable();

            $table->foreign('company_id')->references('id')->on('companies');
            $table->foreign(['company_id', 'work_order_id'])->references(['company_id', 'id'])->on('work_orders');
            $table->foreign(['company_id', 'technician_id'])->references(['company_id', 'id'])->on('technicians');
            $table->foreign(['company_id', 'assigned_by'])->references(['company_id', 'user_id'])->on('company_user');
            $table->foreign(['company_id', 'unassigned_by'])->references(['company_id', 'user_id'])->on('company_user');
            $table->unique(['company_id', 'id']);
        });

        DB::statement('ALTER TABLE work_order_assignments ADD CONSTRAINT work_order_assignments_interval_check CHECK (unassigned_at IS NULL OR unassigned_at >= assigned_at)');
        DB::statement('ALTER TABLE work_order_assignments ADD CONSTRAINT work_order_assignments_closed_by_check CHECK ((unassigned_at IS NULL) = (unassigned_by IS NULL))');
        // At most one current assignment per order (BR-WO-21)
        DB::statement('CREATE UNIQUE INDEX work_order_assignments_one_current ON work_order_assignments (company_id, work_order_id) WHERE unassigned_at IS NULL');
        DB::statement('CREATE INDEX work_order_assignments_by_order ON work_order_assignments (company_id, work_order_id, assigned_at)');
        // The history of the technician, current and previous (BR-TEC-04)
        DB::statement('CREATE INDEX work_order_assignments_by_technician ON work_order_assignments (company_id, technician_id, assigned_at DESC)');

        // A row is written once and may only be closed (6.4); nothing is deleted
        DB::statement("CREATE TRIGGER work_order_assignments_immutable_columns BEFORE UPDATE ON work_order_assignments FOR EACH ROW EXECUTE FUNCTION forbid_column_update('id','company_id','work_order_id','technician_id','assigned_at','assigned_by')");
        DB::statement('CREATE TRIGGER work_order_assignments_no_delete BEFORE DELETE ON work_order_assignments FOR EACH ROW EXECUTE FUNCTION forbid_append_only_change()');
    }

    private function statusHistory(): void
    {
        Schema::create('work_order_status_history', function (Blueprint $table): void {
            $table->uuid('id')->primary()->default(DB::raw('uuidv7()'));
            $table->uuid('company_id');
            $table->uuid('work_order_id');
            $table->string('transition_code', 4);
            $table->string('from_status', 20);
            $table->string('to_status', 20);
            $table->uuid('actor_user_id');
            $table->string('actor_type', 10)->default('user');
            $table->timestampTz('occurred_at', 6);
            $table->text('reason')->nullable();
            $table->string('waiting_reason', 20)->nullable();
            $table->text('note')->nullable();
            $table->string('outcome', 20)->nullable();
            $table->string('request_id', 64)->nullable();

            $table->foreign('company_id')->references('id')->on('companies');
            $table->foreign(['company_id', 'work_order_id'])->references(['company_id', 'id'])->on('work_orders');
            $table->foreign(['company_id', 'actor_user_id'])->references(['company_id', 'user_id'])->on('company_user');
            $table->unique(['company_id', 'id']);
        });

        DB::statement("ALTER TABLE work_order_status_history ADD CONSTRAINT work_order_status_history_actor_type_check CHECK (actor_type IN ('user','customer','system'))");
        // The 18 transitions of the MVP (6.2): a pair that is not here can never be stored, whatever the application does. T19 is a future version.
        DB::statement(<<<'SQL'
            ALTER TABLE work_order_status_history ADD CONSTRAINT work_order_status_history_transition_check CHECK ((transition_code, from_status, to_status) IN (
                ('T01','open','assigned'), ('T02','open','cancelled'), ('T03','assigned','scheduled'), ('T04','assigned','open'),
                ('T05','assigned','in_progress'), ('T06','assigned','cancelled'), ('T07','scheduled','in_progress'), ('T08','scheduled','assigned'),
                ('T09','scheduled','open'), ('T10','scheduled','cancelled'), ('T11','in_progress','waiting'), ('T12','in_progress','completed'),
                ('T13','in_progress','cancelled'), ('T14','waiting','in_progress'), ('T15','waiting','scheduled'), ('T16','waiting','cancelled'),
                ('T17','completed','closed'), ('T18','completed','in_progress')
            ))
            SQL);
        DB::statement('CREATE INDEX work_order_status_history_timeline ON work_order_status_history (company_id, work_order_id, occurred_at, id)');
        DB::statement('CREATE TRIGGER work_order_status_history_append_only BEFORE UPDATE OR DELETE ON work_order_status_history FOR EACH ROW EXECUTE FUNCTION forbid_append_only_change()');
    }
};
