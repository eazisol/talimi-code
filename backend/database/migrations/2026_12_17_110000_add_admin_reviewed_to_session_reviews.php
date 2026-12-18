<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * PROVIDER-R-1: once an administrator re-publishes a review that a provider reported, the provider cannot report
 * the same review again. Additive and idempotent; existing rows stay NULL (never reviewed), history is untouched.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('session_reviews') && ! Schema::hasColumn('session_reviews', 'admin_reviewed_at')) {
            Schema::table('session_reviews', function (Blueprint $table) {
                $table->timestamp('admin_reviewed_at')->nullable();
            });
        }
    }

    public function down(): void
    {
        // Intentionally empty: the rollback is the database backup (no destructive column drop).
    }
};
