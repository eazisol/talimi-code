<?php

namespace Database\Seeders;

use App\Models\Plan;
use Illuminate\Database\Seeder;

class PlanSeeder extends Seeder
{
    public function run(): void
    {
        $plans = [
            [
                'code' => 'free',
                'name' => 'Free',
                'description' => 'Best for exploring.',
                'sort_order' => 1,
                'highlights' => ['3 lectures / week', 'Up to 120 minutes per lecture', 'Basic AI summaries', 'Community access'],
                'price_cents' => 0,
                'interval' => 'monthly',
                'features' => [
                    'uploads_per_week' => 3,
                    'max_lecture_minutes' => 120,
                    'document_ai_per_month' => 30, // fair use for PDF/text summaries; editable in Admin > Plans
                    'storage_mb' => 100,
                    'summaries_limit' => 10,
                    'flashcards_perDeck' => 20,
                ],
            ],
            [
                'code' => 'student',
                'name' => 'Student',
                'description' => 'For students — $20/m once verified, otherwise $25/m.',
                'sort_order' => 2,
                'featured' => true,
                'highlights' => ['Unlimited lecture uploads', 'Advanced AI summaries', 'Flashcards & quizzes', 'PDF export', 'Course archive'],
                'price_cents' => 2500,
                'verified_price_cents' => 2000,
                'interval' => 'monthly',
                'features' => [
                    'uploads_per_month' => 30,
                    'max_lecture_minutes' => -1,
                    'storage_mb' => 5000,
                    'summaries_limit' => -1,
                    'flashcards_perDeck' => 100,
                ],
            ],
            [
                'code' => 'provider',
                'audience' => 'provider',
                'name' => 'Service provider',
                'description' => 'For mentors and tutors.',
                'sort_order' => 3,
                'highlights' => ['Provider profile', 'Session management', 'Student messaging', 'Earnings dashboard'],
                'price_cents' => 4999,
                'interval' => 'monthly',
                'features' => [
                    'uploads_per_month' => -1,
                    'max_lecture_minutes' => -1,
                    'storage_mb' => 50000,
                    'summaries_limit' => -1,
                    'flashcards_perDeck' => -1,
                ],
            ],
        ];

        foreach ($plans as $plan) {
            Plan::updateOrCreate(['code' => $plan['code']], $plan);
        }
    }
}
