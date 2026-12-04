<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // AI summary of an authorized meeting recording's transcript. Private by default; the provider reviews/edits it and shares it
        // independently of the recording. The text is encrypted at rest (sensitive meeting content).
        Schema::create('zoom_meeting_summaries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('zoom_meeting_id')->unique()->constrained('zoom_meetings')->cascadeOnDelete();
            $table->string('status', 12)->default('none');           // none | queued | processing | ready | failed | quota
            $table->string('stage', 24)->nullable();                 // fetching_transcript | summarizing
            $table->longText('summary_text')->nullable();            // encrypted (cast)
            $table->boolean('edited')->default(false);
            $table->string('error_code', 40)->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('generated_at')->nullable();
            $table->timestamp('shared_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('zoom_meeting_summaries');
    }
};
