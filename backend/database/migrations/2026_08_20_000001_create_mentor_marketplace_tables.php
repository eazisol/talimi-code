<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mentor_profiles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('slug')->unique();
            $table->string('profession')->nullable();
            $table->string('field')->nullable();          // major / field of study
            $table->foreignId('major_id')->nullable()->constrained()->nullOnDelete();
            $table->string('university')->nullable();
            $table->foreignId('college_id')->nullable()->constrained()->nullOnDelete();
            $table->string('degree')->nullable();
            $table->text('bio')->nullable();
            $table->string('experience')->nullable();
            $table->json('languages')->nullable();
            $table->json('tags')->nullable();
            $table->unsignedInteger('chat_price_cents')->default(0);
            $table->unsignedInteger('zoom_price_cents')->default(0);
            $table->string('timezone', 64)->default('UTC');
            $table->string('verification_status', 20)->default('pending'); // pending | approved | rejected
            $table->string('certificate_path')->nullable();
            $table->string('certificate_mime')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->foreignId('verified_by')->nullable()->constrained('users')->nullOnDelete();
            $table->boolean('is_listed')->default(false);
            $table->decimal('rating_avg', 3, 2)->default(0);
            $table->unsignedInteger('rating_count')->default(0);
            $table->timestamps();

            $table->index(['verification_status', 'is_listed']);
            $table->index('field');
        });

        Schema::create('mentor_availability', function (Blueprint $table) {
            $table->id();
            $table->foreignId('mentor_profile_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('weekday');   // 0 = Sunday
            $table->time('start_time');
            $table->time('end_time');
            $table->unsignedSmallInteger('slot_minutes')->default(30);
            $table->timestamps();

            $table->index(['mentor_profile_id', 'weekday']);
        });

        Schema::create('mentor_availability_exceptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('mentor_profile_id')->constrained()->cascadeOnDelete();
            $table->date('date');
            $table->boolean('is_blocked')->default(true);
            $table->time('start_time')->nullable();
            $table->time('end_time')->nullable();
            $table->string('note')->nullable();
            $table->timestamps();

            $table->unique(['mentor_profile_id', 'date', 'start_time'], 'mentor_exception_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mentor_availability_exceptions');
        Schema::dropIfExists('mentor_availability');
        Schema::dropIfExists('mentor_profiles');
    }
};
