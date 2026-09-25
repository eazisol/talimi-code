<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The language used to be a fixed enum. Students can now type any language
     * name ("Turkish", "Swiss German"), so the column becomes a short string.
     */
    public function up(): void
    {
        Schema::table('lectures', function (Blueprint $table) {
            $table->string('language', 64)->default('auto')->change();
        });
    }

    public function down(): void
    {
        Schema::table('lectures', function (Blueprint $table) {
            $table->enum('language', ['auto', 'en', 'he', 'ar', 'fr', 'es'])->default('auto')->change();
        });
    }
};
