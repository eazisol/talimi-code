<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('college_major', function (Blueprint $table) {
            $table->foreignId('college_id')->constrained()->onDelete('cascade');
            $table->foreignId('major_id')->constrained()->onDelete('cascade');
            $table->primary(['college_id', 'major_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('college_major');
    }
};
