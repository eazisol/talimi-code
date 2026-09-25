<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('glossary_terms', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('summary_id')->nullable()->constrained()->nullOnDelete();
            $table->string('term');
            $table->text('definition');
            $table->string('source', 20)->default('manual'); // manual | ai
            $table->timestamps();

            $table->index(['user_id', 'term']);
            $table->index(['user_id', 'summary_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('glossary_terms');
    }
};
