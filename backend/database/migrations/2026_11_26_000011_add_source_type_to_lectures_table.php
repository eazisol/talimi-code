<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * CM-B5: Extend lectures to track non-audio source types (PDF, written notes, manual text).
 *
 * source_type: 'audio' (default, existing lectures), 'pdf', 'text', 'manual'
 * document_path: private-storage path for PDF/text uploads; null for audio lectures.
 *
 * audio_path, audio_mime, audio_size are made nullable so non-audio lectures do not
 * need to store dummy audio values.
 *
 * NOTE: Do NOT run on backend/database/database.sqlite (the live development database).
 *       Run on a copy or staging only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('lectures', function (Blueprint $table) {
            // Which pipeline path should process this lecture.
            $table->string('source_type', 20)->default('audio')->after('book_id');

            // For pdf / text / manual: storage path of the uploaded document.
            $table->string('document_path')->nullable()->after('source_type');

            // Allow audio-free lectures — these three columns are meaningless for PDFs/text.
            $table->string('audio_path')->nullable()->change();
            $table->string('audio_mime')->nullable()->change();
            $table->bigInteger('audio_size')->nullable()->change();
        });
    }

    public function down(): void
    {
        // Deliberately does NOT make audio_path / audio_mime / audio_size NOT NULL again: once PDF,
        // text or manual lectures exist those columns hold NULLs, and re-tightening them fails (on
        // SQLite it also leaves the table half rolled back). Dropping only the added columns is
        // lossless for audio lectures and safe on every driver.
        Schema::table('lectures', function (Blueprint $table) {
            $table->dropColumn(['source_type', 'document_path']);
        });
    }
};
