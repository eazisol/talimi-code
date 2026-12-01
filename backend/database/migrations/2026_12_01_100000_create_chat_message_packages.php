<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A payment offer may be a package of chat messages (client decision 2026-12-01).
        Schema::table('chat_offers', function (Blueprint $table) {
            $table->unsignedSmallInteger('message_quantity')->nullable()->after('price_cents');
        });

        // The student's balance for an ACCEPTED package offer. It stays `pending_payment` until a payment is confirmed; with real
        // payments disabled nothing can activate it, and the counting rule is blocked until the client confirms it.
        Schema::create('chat_message_packages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('chat_offer_id')->unique()->constrained('chat_offers')->cascadeOnDelete();
            $table->foreignId('conversation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('student_id')->constrained('users')->cascadeOnDelete();
            $table->foreignId('provider_id')->constrained('users')->cascadeOnDelete();
            $table->unsignedSmallInteger('total_messages');
            $table->unsignedSmallInteger('used_messages')->default(0);
            $table->string('status', 20)->default('pending_payment'); // pending_payment | active | exhausted | cancelled
            $table->string('payment_reference', 80)->nullable();
            $table->timestamp('activated_at')->nullable();
            $table->timestamps();
            $table->index(['conversation_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chat_message_packages');
        Schema::table('chat_offers', function (Blueprint $table) {
            $table->dropColumn('message_quantity');
        });
    }
};
