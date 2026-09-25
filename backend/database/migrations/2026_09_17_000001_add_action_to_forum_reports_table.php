<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('forum_reports', function (Blueprint $table) {
            // What the moderator did when resolving the report: none|hide|delete|ban.
            $table->string('action')->nullable()->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('forum_reports', function (Blueprint $table) {
            $table->dropColumn('action');
        });
    }
};
