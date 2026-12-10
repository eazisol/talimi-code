<?php

namespace App\Console\Commands;

use App\Models\Plan;
use Illuminate\Console\Command;

class EnsurePremiumDraftPlan extends Command
{
    protected $signature = 'plans:ensure-premium-draft';

    protected $description = 'Create the DRAFT Premium plan (limits copied from the Student plan, NO prices) if it does not exist. Idempotent; never activates or prices anything.';

    public function handle(): int
    {
        if (Plan::where('code', 'premium')->exists()) {
            $this->info('Premium plan already exists.');

            return self::SUCCESS;
        }
        $base = Plan::where('code', 'student')->first();
        Plan::create([
            'code' => 'premium', 'name' => 'Premium', 'status' => 'draft', 'description' => 'Draft: prices and limits are set by an administrator before publishing.',
            'price_cents' => 0, 'interval' => 'monthly', 'sort_order' => 2, 'featured' => false, 'community_access' => true,
            'features' => $base?->features ?? ['uploads_per_month' => 30, 'max_lecture_minutes' => -1],
            'highlights' => $base?->highlights ?? [], 'prices' => [], 'trial_days' => 0, 'annual_discount_percent' => 0,
        ]);
        $this->info('Draft Premium plan created (no prices, not visible, not purchasable).');

        return self::SUCCESS;
    }
}
