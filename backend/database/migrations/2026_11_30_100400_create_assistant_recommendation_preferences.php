<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Student's saved matching preferences for assistant recommendations (private to the student, opt-out via `enabled`).
        Schema::create('assistant_recommendation_preferences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->boolean('enabled')->default(true);
            $table->string('expertise', 80)->nullable();
            $table->string('language', 40)->nullable();
            $table->boolean('available_only')->default(false);
            $table->unsignedInteger('max_price_cents')->nullable();
            $table->string('gender_preference', 12)->nullable(); // stored, but ignored while sensitive filters are disabled by policy
            $table->timestamps();
        });

        // Voluntary, optional provider field. Never returned by public provider endpoints; only usable as a filter once the
        // sensitive-filter policy is approved (config/assistant_matching.php).
        if (Schema::hasTable('mentor_profiles') && ! Schema::hasColumn('mentor_profiles', 'gender')) {
            Schema::table('mentor_profiles', function (Blueprint $table) {
                $table->string('gender', 12)->nullable();
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('assistant_recommendation_preferences');
        if (Schema::hasColumn('mentor_profiles', 'gender')) {
            Schema::table('mentor_profiles', function (Blueprint $table) {
                $table->dropColumn('gender');
            });
        }
    }
};
