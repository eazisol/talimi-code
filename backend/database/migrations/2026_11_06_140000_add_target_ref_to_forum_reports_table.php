<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('forum_reports', function (Blueprint $table) {
            // Stable string reference for targets that have no numeric forum id
            // (community group pages: "<group-id>" or "<group-id>:<post-id>").
            $table->string('target_ref', 120)->nullable()->after('target_id');
            $table->index(['user_id', 'target_type', 'target_id']);
        });
    }

    public function down(): void
    {
        Schema::table('forum_reports', function (Blueprint $table) {
            $table->dropIndex(['user_id', 'target_type', 'target_id']);
            $table->dropColumn('target_ref');
        });
    }
};
