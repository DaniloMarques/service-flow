<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

// data-model.md 6.4: `notification_attempts` is append-only. The privileges already keep `sf_app` from UPDATE and DELETE; this is
// the second barrier, the same function as `audit_logs` (an UPDATE is refused for everyone, a DELETE only for `sf_maintenance`, the
// retention of the attempts that goes with the notification, BR-NOT-10).
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('CREATE TRIGGER notification_attempts_append_only BEFORE UPDATE OR DELETE ON notification_attempts FOR EACH ROW EXECUTE FUNCTION forbid_append_only_change()');
    }

    public function down(): void
    {
        DB::statement('DROP TRIGGER IF EXISTS notification_attempts_append_only ON notification_attempts');
    }
};
