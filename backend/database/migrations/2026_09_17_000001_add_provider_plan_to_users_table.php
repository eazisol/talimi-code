<?php

use App\Services\ProviderAccess;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A verified provider only becomes bookable once an admin switches on their
     * provider plan. Everyone who was already approved when this shipped is
     * grandfathered in, so no live provider vanishes from the marketplace.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('provider_plan_active')->default(false)->after('status');
            $table->timestamp('provider_plan_activated_at')->nullable()->after('provider_plan_active');
        });

        ProviderAccess::grandfatherApprovedProviders();
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['provider_plan_active', 'provider_plan_activated_at']);
        });
    }
};
