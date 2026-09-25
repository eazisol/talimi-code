<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plans', function (Blueprint $table) {
            $table->string('description')->nullable()->after('name');
            $table->json('highlights')->nullable()->after('features');
            $table->boolean('featured')->default(false)->after('highlights');
            $table->integer('sort_order')->default(0)->after('featured');
        });
    }

    public function down(): void
    {
        Schema::table('plans', function (Blueprint $table) {
            $table->dropColumn(['description', 'highlights', 'featured', 'sort_order']);
        });
    }
};
