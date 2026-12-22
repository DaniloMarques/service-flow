<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// the ETag of the logo object as it was when it was verified at the confirmation. The delivery compares it with the one the
// storage reports now: an object written again through the presigned URL after the check is not delivered.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('companies', function (Blueprint $table): void {
            $table->string('logo_etag', 100)->nullable()->after('logo_content_type');
        });
    }

    public function down(): void
    {
        Schema::table('companies', function (Blueprint $table): void {
            $table->dropColumn('logo_etag');
        });
    }
};
