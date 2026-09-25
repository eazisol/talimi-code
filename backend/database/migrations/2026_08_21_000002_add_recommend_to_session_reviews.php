<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('session_reviews', function (Blueprint $table) {
            $table->boolean('recommend')->nullable()->after('rating');
        });
    }

    public function down(): void
    {
        Schema::table('session_reviews', function (Blueprint $table) {
            $table->dropColumn('recommend');
        });
    }
};
