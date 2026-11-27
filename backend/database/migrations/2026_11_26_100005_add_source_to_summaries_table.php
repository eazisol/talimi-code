<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Batch 9 / CM-B9 — add source tracking columns to summaries.
 *
 * source:     'lecture' | 'whatsapp' | null (existing rows stay null)
 * source_ref: opaque string identifying the origin within that source type;
 *             for 'whatsapp' it is the whatsapp_group_id cast to string.
 *
 * These columns are nullable and optional — existing summaries are unaffected.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('summaries', function (Blueprint $table) {
            $table->string('source', 32)->nullable()->default(null)->after('model')
                ->comment('lecture | whatsapp | null');
            $table->string('source_ref', 128)->nullable()->default(null)->after('source')
                ->comment('Opaque reference within source (e.g. whatsapp_group_id)');

            $table->index(['source', 'source_ref'], 'summaries_source_ref_idx');
        });
    }

    public function down(): void
    {
        Schema::table('summaries', function (Blueprint $table) {
            $table->dropIndex('summaries_source_ref_idx');
            $table->dropColumn(['source', 'source_ref']);
        });
    }
};
