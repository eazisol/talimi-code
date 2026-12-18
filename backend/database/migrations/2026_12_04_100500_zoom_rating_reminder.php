<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('zoom_meetings', function (Blueprint $table) {
            $table->timestamp('rating_prompted_at')->nullable();    // the "please rate" notification at completion
            $table->timestamp('rating_reminded_at')->nullable();    // one reminder for whoever has not rated a day later
        });
    }

    public function down(): void
    {
        Schema::table('zoom_meetings', function (Blueprint $table) {
            $table->dropColumn(['rating_prompted_at', 'rating_reminded_at']);
        });
    }
};
