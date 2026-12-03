<?php

use App\Support\CommissionPolicy;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    public function up(): void
    {
        // Append-only: a previously saved percentage other than 5 % gets a labeled 5 % row on top (visible in the admin history).
        CommissionPolicy::apply();
    }

    public function down(): void
    {
        // History is append-only and is not rewritten on rollback.
    }
};
