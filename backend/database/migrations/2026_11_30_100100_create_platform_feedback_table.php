<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Private feedback / complaints addressed to the platform administrators only (never to the other user).
        // Anonymous rows keep NO submitter id (user_id stays NULL), so even the database cannot reveal the author.
        Schema::create('platform_feedback', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->boolean('anonymous')->default(true);
            $table->string('category', 24)->default('general'); // general | complaint | suggestion
            $table->foreignId('about_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('message');
            $table->string('status', 16)->default('new'); // new | reviewed | resolved | dismissed
            $table->text('admin_note')->nullable();
            $table->foreignId('handled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['status', 'category']);
            $table->index('about_user_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('platform_feedback');
    }
};
