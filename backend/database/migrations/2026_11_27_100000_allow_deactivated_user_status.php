<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * #5: a person can deactivate their own account, so users.status gains a third value, "deactivated".
 * The column was an ENUM('active','suspended'); it becomes a short string (same default) so the value set is
 * enforced by the application (App\Enums\UserStatus) and no database-specific ENUM alteration is needed.
 * Existing rows are untouched.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('status', 20)->default('active')->change();
        });
    }

    public function down(): void
    {
        // "deactivated" cannot exist in the old enum: such accounts come back as suspended (still locked out).
        DB::table('users')->where('status', 'deactivated')->update(['status' => 'suspended']);

        Schema::table('users', function (Blueprint $table) {
            $table->enum('status', ['active', 'suspended'])->default('active')->change();
        });
    }
};
