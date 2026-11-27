<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * WhatsApp automatic phone matching (#63, client decision 2026-11-27).
 *
 * A student is matched to an approved group only through a VERIFIED phone number (they prove it by a one-time code sent to
 * that number on WhatsApp), compared with the group's real participants as Green API reports them. Never an unverified number.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('phone_normalized', 20)->nullable()->after('phone');
            $table->timestamp('phone_verified_at')->nullable()->after('phone_normalized');
            $table->index('phone_normalized');
        });

        Schema::create('phone_verifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('phone_normalized', 20);
            $table->string('code_hash');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->timestamp('expires_at');
            $table->timestamp('verified_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'created_at']);
        });

        Schema::create('whatsapp_group_participants', function (Blueprint $table) {
            $table->id();
            $table->foreignId('whatsapp_group_id')->constrained('whatsapp_groups')->cascadeOnDelete();
            $table->string('jid', 64);
            $table->string('phone', 20);                       // digits only, from the jid
            $table->boolean('is_admin')->default(false);
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamps();

            $table->unique(['whatsapp_group_id', 'jid']);
            $table->index('phone');
        });

        Schema::create('whatsapp_match_reviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('whatsapp_group_id')->constrained('whatsapp_groups')->cascadeOnDelete();
            $table->foreignId('participant_id')->constrained('whatsapp_group_participants')->cascadeOnDelete();
            $table->string('reason', 32);                      // ambiguous_phone | revoked_before
            $table->json('candidate_user_ids')->nullable();
            $table->string('status', 12)->default('pending');  // pending | resolved | dismissed
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'whatsapp_group_id']);
        });

        Schema::table('whatsapp_group_members', function (Blueprint $table) {
            $table->string('source', 16)->default('admin')->after('status'); // admin | auto_phone
            $table->string('matched_jid', 64)->nullable()->after('source');
        });
    }

    public function down(): void
    {
        Schema::table('whatsapp_group_members', function (Blueprint $table) {
            $table->dropColumn(['source', 'matched_jid']);
        });
        Schema::dropIfExists('whatsapp_match_reviews');
        Schema::dropIfExists('whatsapp_group_participants');
        Schema::dropIfExists('phone_verifications');
        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['phone_normalized']);
            $table->dropColumn(['phone_normalized', 'phone_verified_at']);
        });
    }
};
