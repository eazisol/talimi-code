<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Batch 9 / CM-B9 — file attachments belonging to WhatsApp messages.
 *
 * Green API provides a time-limited download URL for each media message.
 * GreenApiClient::downloadFile() fetches the bytes; this table records the
 * result once stored in the application filesystem/cloud.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_attachments', function (Blueprint $table) {
            $table->id();

            $table->foreignId('whatsapp_message_id')
                ->constrained('whatsapp_messages')
                ->cascadeOnDelete();

            // Green API media URL (time-limited; kept for audit only after download)
            $table->string('green_api_url', 2048)->nullable();

            $table->string('mime_type', 128)->nullable();
            $table->string('filename')->nullable();
            $table->unsignedBigInteger('file_size_bytes')->nullable();

            // Local storage path after FileService saves it
            $table->string('storage_path', 2048)->nullable();

            // download_status: pending | downloaded | failed
            $table->string('download_status', 32)->default('pending')->index();
            $table->timestamp('downloaded_at')->nullable();
            $table->text('download_error')->nullable();

            $table->timestamps();

            $table->index(['whatsapp_message_id', 'download_status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_attachments');
    }
};
