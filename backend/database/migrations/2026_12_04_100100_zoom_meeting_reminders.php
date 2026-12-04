<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Each reminder is sent at most once per meeting (the job claims the column before it notifies).
        Schema::table('zoom_meetings', function (Blueprint $table) {
            $table->timestamp('reminded_24h_at')->nullable();
            $table->timestamp('reminded_15m_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('zoom_meetings', function (Blueprint $table) {
            $table->dropColumn(['reminded_24h_at', 'reminded_15m_at']);
        });
    }
};
