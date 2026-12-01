<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** QA B-44 / LP-07: messages from the public contact form are stored so none is lost, even while e-mail delivery is not configured. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('contact_messages', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);
            $table->string('email', 190);
            $table->string('subject', 190)->nullable();
            $table->text('message');
            $table->string('locale', 5)->nullable();
            $table->string('status', 20)->default('new'); // new | handled
            $table->string('email_status', 20)->nullable(); // sent | skipped | failed
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contact_messages');
    }
};
