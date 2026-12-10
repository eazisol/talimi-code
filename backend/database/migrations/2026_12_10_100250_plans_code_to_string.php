<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// The plan code was a fixed enum (free/student/provider). Administrators can now create plans (for example "premium"), so it becomes a plain
// string. Existing values are untouched.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plans', fn (Blueprint $t) => $t->string('code', 40)->change());
    }

    public function down(): void
    {
        // Intentionally irreversible: narrowing back to the old enum would reject admin-created plans.
    }
};
