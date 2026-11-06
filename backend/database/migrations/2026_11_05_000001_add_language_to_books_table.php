<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The language a book is written in. Same shape as lectures.language
     * (a short string holding either a known code like "en" or a language
     * name the student typed via "Other"), but nullable so existing books
     * and uploads that skip the field stay valid.
     */
    public function up(): void
    {
        Schema::table('books', function (Blueprint $table) {
            $table->string('language', 64)->nullable()->after('author');
        });
    }

    public function down(): void
    {
        Schema::table('books', function (Blueprint $table) {
            $table->dropColumn('language');
        });
    }
};
