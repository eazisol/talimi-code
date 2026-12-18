<?php

use App\Support\SubjectCatalog;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subject_categories', function (Blueprint $table) {
            $table->id();
            $table->string('slug', 80)->unique();
            $table->string('name_en');
            $table->string('name_ar')->nullable();
            $table->string('name_he')->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('subjects', function (Blueprint $table) {
            $table->id();
            $table->foreignId('subject_category_id')->constrained('subject_categories')->cascadeOnDelete();
            $table->string('slug', 160)->unique();
            $table->string('name_en');
            $table->string('name_ar')->nullable();
            $table->string('name_he')->nullable();
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->unique(['subject_category_id', 'name_en']);
        });

        // Existing providers keep their free-text `field`; subjects are an additional structured selection.
        Schema::create('mentor_profile_subject', function (Blueprint $table) {
            $table->foreignId('mentor_profile_id')->constrained()->cascadeOnDelete();
            $table->foreignId('subject_id')->constrained('subjects')->cascadeOnDelete();
            $table->primary(['mentor_profile_id', 'subject_id']);
        });

        Schema::create('subject_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('subject_category_id')->nullable()->constrained('subject_categories')->nullOnDelete();
            $table->string('name', 160);
            $table->text('note')->nullable();
            $table->string('status', 16)->default('pending'); // pending | approved | rejected
            $table->foreignId('subject_id')->nullable()->constrained('subjects')->nullOnDelete();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->text('decision_note')->nullable();
            $table->timestamps();
            $table->index(['status', 'created_at']);
        });

        SubjectCatalog::seed();
    }

    public function down(): void
    {
        Schema::dropIfExists('subject_requests');
        Schema::dropIfExists('mentor_profile_subject');
        Schema::dropIfExists('subjects');
        Schema::dropIfExists('subject_categories');
    }
};
