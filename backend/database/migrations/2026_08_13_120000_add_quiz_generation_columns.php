<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('quizzes', function (Blueprint $table) {
            $table->foreignId('folder_id')->nullable()->after('summary_id')->constrained()->onDelete('set null');
            $table->string('status')->default('ready')->after('title');
        });

        Schema::table('quiz_questions', function (Blueprint $table) {
            $table->unsignedInteger('position')->default(0)->after('explanation');
        });

        // The percentage alone can't be recomputed once questions change, so the
        // question count at attempt time is stored alongside the raw score.
        Schema::table('quiz_attempts', function (Blueprint $table) {
            $table->unsignedInteger('total_questions')->default(0)->after('score');
        });
    }

    public function down(): void
    {
        Schema::table('quizzes', function (Blueprint $table) {
            $table->dropForeign(['folder_id']);
            $table->dropColumn(['folder_id', 'status']);
        });

        Schema::table('quiz_questions', function (Blueprint $table) {
            $table->dropColumn('position');
        });

        Schema::table('quiz_attempts', function (Blueprint $table) {
            $table->dropColumn('total_questions');
        });
    }
};
