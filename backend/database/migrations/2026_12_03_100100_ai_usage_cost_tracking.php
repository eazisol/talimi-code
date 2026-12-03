<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Additive only: existing ai_requests rows keep their values and get provider/status defaults. No cost is back-filled:
        // historical rows stay cost_status = 'unknown' (never retroactively priced with a rate that did not exist then).
        Schema::table('ai_requests', function (Blueprint $table) {
            $table->string('provider', 24)->default('unknown')->after('lecture_id');
            $table->string('feature', 48)->nullable()->after('model');
            $table->foreignId('user_id')->nullable()->after('lecture_id')->constrained()->nullOnDelete();
            $table->unsignedInteger('input_tokens')->nullable()->after('tokens_used');
            $table->unsignedInteger('output_tokens')->nullable()->after('input_tokens');
            $table->unsignedInteger('audio_seconds')->nullable()->after('output_tokens');
            $table->string('status', 16)->default('success')->after('duration_ms'); // success | failed | rate_limited | unavailable
            $table->unsignedSmallInteger('attempt')->default(1)->after('status');
            $table->bigInteger('cost_micros')->nullable(); // millionths of a currency unit, integer
            $table->string('cost_currency', 3)->nullable();
            $table->string('cost_status', 16)->default('unknown'); // actual | calculated | free_tier | estimated | unknown
            $table->foreignId('rate_id')->nullable();
            $table->index(['created_at', 'provider']);
            $table->index(['feature', 'created_at']);
        });

        // Effective-dated price list entered by an admin from the provider's official pricing page. Empty until entered:
        // nothing is invented. A request uses the newest rate whose effective_from <= the request time.
        Schema::create('ai_pricing_rates', function (Blueprint $table) {
            $table->id();
            $table->string('provider', 24);
            $table->string('model');
            $table->string('unit', 24); // input_token | output_token | audio_second | request
            $table->unsignedBigInteger('price_micros_per_million'); // currency millionths per 1,000,000 units (USD 0.075 per 1M tokens = 75000)
            $table->string('currency', 3)->default('USD');
            $table->string('status', 16)->default('calculated'); // calculated | free_tier | estimated
            $table->timestamp('effective_from');
            $table->string('source_url', 300)->nullable();
            $table->text('note')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['provider', 'model', 'unit', 'effective_from']);
        });

        // Infrastructure expenses are manual, labeled entries (never inferred).
        Schema::create('infrastructure_expenses', function (Blueprint $table) {
            $table->id();
            $table->string('label', 160);
            $table->string('category', 48)->nullable();
            $table->bigInteger('amount_minor');
            $table->string('currency', 3);
            $table->date('incurred_on');
            $table->string('source', 24)->default('manual'); // manual | verified_invoice
            $table->text('note')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('infrastructure_expenses');
        Schema::dropIfExists('ai_pricing_rates');
        Schema::table('ai_requests', function (Blueprint $table) {
            $table->dropIndex(['created_at', 'provider']);
            $table->dropIndex(['feature', 'created_at']);
            $table->dropConstrainedForeignId('user_id');
            $table->dropColumn(['provider', 'feature', 'input_tokens', 'output_tokens', 'audio_seconds', 'status', 'attempt', 'cost_micros', 'cost_currency', 'cost_status', 'rate_id']);
        });
    }
};
