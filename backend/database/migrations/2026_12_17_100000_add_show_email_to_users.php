<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Provider feedback ST-3: a user decides whether other people may see their e-mail address.
 * Additive and idempotent. The default is FALSE (private) for every existing and new account.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('users', 'show_email')) {
            Schema::table('users', function (Blueprint $table) {
                $table->boolean('show_email')->default(false);
            });
        }
    }

    public function down(): void
    {
        // Intentionally empty: the rollback is the database backup (same policy as the Stripe migrations).
    }
};
