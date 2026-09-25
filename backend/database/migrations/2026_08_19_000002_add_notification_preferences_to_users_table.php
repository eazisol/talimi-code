<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const DEFAULT_NOTIFICATION_PREFERENCES = [
        'email_summaries' => true,
        'email_sessions' => true,
        'product_updates' => false,
    ];

    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->json('notification_preferences')->nullable()->after('status');
        });

        DB::table('users')
            ->whereNull('notification_preferences')
            ->update([
                'notification_preferences' => json_encode(self::DEFAULT_NOTIFICATION_PREFERENCES),
            ]);
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('notification_preferences');
        });
    }
};
