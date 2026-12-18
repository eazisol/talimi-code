<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Provider-controlled meeting materials. Nothing is visible to the student until the provider explicitly shares it,
        // and sharing can be revoked at any time. `source` is always 'manual': real Zoom detection needs Zoom credentials and
        // is not implemented, so this never claims an automatic recording.
        Schema::create('session_materials', function (Blueprint $table) {
            $table->id();
            $table->foreignId('mentor_session_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 16); // summary | recording
            $table->text('summary_text')->nullable();
            $table->string('recording_url', 500)->nullable();
            $table->string('source', 16)->default('manual');
            $table->boolean('consent_confirmed')->default(false); // provider confirms participants consented to the recording
            $table->timestamp('shared_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
            $table->unique(['mentor_session_id', 'kind']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('session_materials');
    }
};
