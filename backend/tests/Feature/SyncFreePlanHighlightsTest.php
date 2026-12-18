<?php

namespace Tests\Feature;

use App\Models\Plan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SyncFreePlanHighlightsTest extends TestCase
{
    use RefreshDatabase;

    public function test_only_free_highlights_change_and_quota_features_are_untouched(): void
    {
        $free = Plan::create(['code' => 'free', 'name' => 'Free', 'price_cents' => 0, 'interval' => 'monthly',
            'features' => ['uploads_per_week' => 3, 'max_lecture_minutes' => 120],
            'highlights' => ['3 recordings / month', 'Up to 60 minutes per recording', 'Community access']]);
        $paid = Plan::create(['code' => 'student', 'name' => 'Student', 'price_cents' => 900, 'interval' => 'monthly',
            'features' => [], 'highlights' => ['3 recordings / month']]);

        $this->artisan('plans:sync-free-highlights', ['--dry-run' => true])->assertSuccessful();
        $this->assertSame('3 recordings / month', $free->fresh()->highlights[0]);

        $this->artisan('plans:sync-free-highlights')->assertSuccessful();
        $this->assertSame(['3 lectures / week', 'Up to 120 minutes per lecture', 'Community access'], $free->fresh()->highlights);
        $this->assertSame(3, $free->fresh()->features['uploads_per_week']);
        $this->assertSame(['3 recordings / month'], $paid->fresh()->highlights);

        $this->artisan('plans:sync-free-highlights')->assertSuccessful(); // idempotent
    }
}
