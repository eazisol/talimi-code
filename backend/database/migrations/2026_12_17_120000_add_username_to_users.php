<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * STUDENT-M-2: every account may hold one unique, case-insensitive username
 * next to its (non-unique) display name. Additive and nullable: existing
 * accounts keep working and are asked to choose one at their next login.
 * `username_lower` carries the unique index so uniqueness is enforced by the
 * database under concurrent writes. down() is intentionally empty (the
 * rollback is the database backup), matching the other release migrations.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'username')) {
            Schema::table('users', function (Blueprint $table) {
                $table->string('username', 30)->nullable()->after('name');
                $table->string('username_lower', 30)->nullable()->unique()->after('username');
                $table->timestamp('username_changed_at')->nullable()->after('username_lower');
            });
        }
    }

    public function down(): void
    {
        // Intentionally empty.
    }
};
