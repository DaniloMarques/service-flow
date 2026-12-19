<?php

use App\Modules\Identity\Rbac\PermissionCatalog;
use Illuminate\Database\Migrations\Migration;

// System seed (multi-tenancy.md 9.3): upserts the global catalog from config/rbac.php, never deletes.
return new class extends Migration
{
    public function up(): void
    {
        PermissionCatalog::sync();
    }

    public function down(): void
    {
        // The catalog is dropped with the permissions table.
    }
};
