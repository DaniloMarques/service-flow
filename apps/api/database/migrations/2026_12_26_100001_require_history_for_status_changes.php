<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// data-model.md 5.7 and 6.2 (BR-AUD-01, BR-WO-T00): "no event, no change of status", enforced by the database itself.
//
// `work_order_status_history` already carries the CHECK of the 18 permitted (code, from, to) triples, so a row for any other pair can never be
// stored. This migration closes the other side: a change of `work_orders.status` is only valid when, at commit, the history holds the row of
// THAT change (from the old status to the new one, at the instant the order says it changed). So the status cannot move by a pair outside the
// matrix (there is no history row it could match, the CHECK refuses it), and it cannot move without leaving its row, even if the application
// forgets to write it. The trigger is deferred: the application writes the order and then the row inside one transaction.
return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            CREATE OR REPLACE FUNCTION require_status_history() RETURNS trigger
            LANGUAGE plpgsql AS $$
            BEGIN
                IF NEW.status IS DISTINCT FROM OLD.status AND NOT EXISTS (
                    SELECT 1 FROM work_order_status_history h
                    WHERE h.company_id = NEW.company_id AND h.work_order_id = NEW.id
                      AND h.from_status = OLD.status AND h.to_status = NEW.status
                      AND h.occurred_at = NEW.status_changed_at
                ) THEN
                    RAISE EXCEPTION 'work order %: status % to % has no row in the status history', NEW.id, OLD.status, NEW.status
                        USING ERRCODE = 'check_violation';
                END IF;
                RETURN NULL;
            END
            $$
            SQL);

        DB::statement('CREATE CONSTRAINT TRIGGER work_orders_status_needs_history AFTER UPDATE OF status ON work_orders DEFERRABLE INITIALLY DEFERRED FOR EACH ROW EXECUTE FUNCTION require_status_history()');
    }

    public function down(): void
    {
        DB::statement('DROP TRIGGER IF EXISTS work_orders_status_needs_history ON work_orders');
        DB::statement('DROP FUNCTION IF EXISTS require_status_history()');
    }
};
