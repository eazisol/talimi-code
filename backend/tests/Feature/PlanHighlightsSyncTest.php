<?php

namespace Tests\Feature;

use App\Models\Plan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** QA C-05: the quota lines shown on pricing/landing are generated from the plan limits that are enforced. */
class PlanHighlightsSyncTest extends TestCase
{
    use RefreshDatabase;

    public function test_quota_lines_follow_the_plan_features_whatever_the_stored_text_says(): void
    {
        Plan::create([
            'code' => 'free', 'name' => 'Free', 'price_cents' => 0, 'interval' => 'month', 'sort_order' => 1,
            'features' => ['uploads_per_week' => 3, 'max_lecture_minutes' => 120],
            'highlights' => ['3 recordings / month', 'Up to 60 minutes per recording', 'AI summaries'],
        ]);

        $lines = $this->getJson('/api/v1/plans')->assertOk()->json('data.0.highlights');
        $this->assertSame(['3 lectures / week', 'Up to 120 minutes per lecture', 'AI summaries'], $lines);
    }

    public function test_a_changed_limit_changes_the_text_everywhere(): void
    {
        Plan::create([
            'code' => 'free', 'name' => 'Free', 'price_cents' => 0, 'interval' => 'month', 'sort_order' => 1,
            'features' => ['uploads_per_week' => 5, 'max_lecture_minutes' => 90],
            'highlights' => ['3 lectures / week', 'Up to 120 minutes per lecture'],
        ]);

        $this->assertSame(['5 lectures / week', 'Up to 90 minutes per lecture'], $this->getJson('/api/v1/plans')->json('data.0.highlights'));
    }

    public function test_plans_without_these_limits_keep_their_stored_lines(): void
    {
        Plan::create(['code' => 'student', 'name' => 'Student', 'price_cents' => 900, 'interval' => 'month', 'sort_order' => 2, 'features' => ['uploads_per_week' => -1], 'highlights' => ['Unlimited lectures', 'Priority support']]);
        $this->assertSame(['Unlimited lectures', 'Priority support'], $this->getJson('/api/v1/plans')->json('data.0.highlights'));
    }
}
