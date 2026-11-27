<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Batch 3 (CM-B3): extend Ask AI for the persistent chat panel.
 *
 * - thread_id: self-reference groups a follow-up into the same conversation thread.
 *   NULL = standalone question; non-null = follow-up, points to the first message in that thread.
 * - action: 'ask' (plain Q&A), 'rewrite' (paragraph improvement), 'graph' (chart suggestion).
 * - proposal: JSON blob returned for rewrite/graph actions so the student can preview/apply it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('summary_ai_questions', function (Blueprint $table) {
            $table->unsignedBigInteger('thread_id')->nullable()->after('id');
            $table->string('action', 20)->default('ask')->after('answer');
            $table->longText('proposal')->nullable()->after('action');

            $table->index('thread_id');
        });
    }

    public function down(): void
    {
        Schema::table('summary_ai_questions', function (Blueprint $table) {
            $table->dropIndex(['thread_id']);
            $table->dropColumn(['thread_id', 'action', 'proposal']);
        });
    }
};
