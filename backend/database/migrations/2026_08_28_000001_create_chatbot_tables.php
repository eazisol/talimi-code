<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Per-role header shown at the top of the assistant panel.
        Schema::create('chatbot_greetings', function (Blueprint $table) {
            $table->id();
            $table->enum('role', ['student', 'mentor', 'admin'])->unique();
            $table->json('title');          // { "en": "...", "ar": "...", "he": "..." }
            $table->json('body')->nullable();
            $table->timestamps();
        });

        // The guided option tree. A node with children is a menu; a node with a
        // route is a destination. Labels/hints are stored per locale as JSON.
        Schema::create('chatbot_options', function (Blueprint $table) {
            $table->id();
            $table->foreignId('parent_id')->nullable()->constrained('chatbot_options')->cascadeOnDelete();
            $table->enum('role', ['student', 'mentor', 'admin']);
            $table->json('label');
            $table->json('hint')->nullable();
            $table->string('icon')->nullable();   // lucide-react icon name
            $table->string('route')->nullable();  // frontend path, e.g. /summaries
            $table->unsignedInteger('sort_order')->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['role', 'parent_id', 'sort_order']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('chatbot_options');
        Schema::dropIfExists('chatbot_greetings');
    }
};
