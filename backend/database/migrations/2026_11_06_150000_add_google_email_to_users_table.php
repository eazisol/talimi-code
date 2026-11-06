<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The address of the Google account that granted access. It is not the
        // same as the Talimi login email, which the status endpoint used to show.
        if (! Schema::hasColumn('users', 'google_email')) {
            Schema::table('users', function (Blueprint $table) {
                $table->string('google_email')->nullable()->after('google_id');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'google_email')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('google_email');
            });
        }
    }
};
