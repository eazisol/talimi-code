<?php

use App\Models\Plan;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

// Adds the recommended fair-use limit for PDF/text summaries to the Free plan record ONLY where an administrator has not set one.
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('plans')) {
            return;
        }
        $free = Plan::where('code', 'free')->first();
        if ($free && ! array_key_exists('document_ai_per_month', (array) $free->features)) {
            $free->features = (array) $free->features + ['document_ai_per_month' => 30];
            $free->save();
        }
    }

    public function down(): void
    {
    }
};
