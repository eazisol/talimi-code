<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Platform Settings: one row per administrator-editable business setting (single source of truth) plus an append-only
// version history (old/new value, who, why) used for audit and rollback. Additive and idempotent: nothing existing is touched.
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('platform_settings')) {
            Schema::create('platform_settings', function (Blueprint $table) {
                $table->id();
                $table->string('key', 120)->unique();
                $table->string('group', 40)->index();
                $table->json('value')->nullable();
                $table->json('scheduled_value')->nullable();
                $table->timestamp('scheduled_at')->nullable();
                $table->unsignedInteger('version')->default(0);
                $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('platform_setting_versions')) {
            Schema::create('platform_setting_versions', function (Blueprint $table) {
                $table->id();
                $table->string('key', 120)->index();
                $table->unsignedInteger('version');
                $table->json('old_value')->nullable();
                $table->json('new_value')->nullable();
                $table->string('action', 20)->default('update'); // update | reset | rollback | schedule | scheduled_applied
                $table->string('reason', 500)->nullable();
                $table->timestamp('effective_at')->nullable();
                $table->foreignId('changed_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamp('created_at')->nullable();
                $table->unique(['key', 'version']);
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_setting_versions');
        Schema::dropIfExists('platform_settings');
    }
};
