<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * QA B-37: a suspension carries a reason and an optional end date. Additive and nullable: existing accounts are untouched.
 * An account with an end date is reinstated automatically the first time it is used after that moment; one without stays
 * suspended until an administrator lifts it (suspension is always a manual decision).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('suspension_reason', 500)->nullable();
            $table->timestamp('suspended_until')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['suspension_reason', 'suspended_until']);
        });
    }
};
