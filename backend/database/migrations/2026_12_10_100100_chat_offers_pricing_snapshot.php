<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Frozen price breakdown (VAT, commission, fees, rounding, FX policy) stored with a payment offer, so a later settings change
// can never alter an offer or transaction that already exists.
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('chat_offers') && ! Schema::hasColumn('chat_offers', 'pricing_snapshot')) {
            Schema::table('chat_offers', fn (Blueprint $t) => $t->json('pricing_snapshot')->nullable());
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('chat_offers', 'pricing_snapshot')) {
            Schema::table('chat_offers', fn (Blueprint $t) => $t->dropColumn('pricing_snapshot'));
        }
    }
};
