<?php

namespace Database\Seeders;

use App\Models\MentorAvailability;
use App\Models\MentorProfile;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class MentorSeeder extends Seeder
{
    public function run(): void
    {
        $mentor = User::updateOrCreate(
            ['email' => 'mentor@talimi.app'],
            [
                'name' => 'Dr. Layla Haddad',
                'password' => Hash::make('password'),
                'role' => 'mentor',
                'locale' => 'en',
                'country' => 'Israel',
                'status' => 'active',
                'email_verified_at' => now(),
            ]
        );

        $profile = MentorProfile::updateOrCreate(
            ['user_id' => $mentor->id],
            [
                'slug' => MentorProfile::uniqueSlug($mentor->name),
                'profession' => 'Senior Lecturer',
                'field' => 'Computer Science',
                'university' => 'Technion',
                'degree' => 'PhD',
                'bio' => 'I help students master algorithms, data structures and exam technique with clear, worked examples.',
                'experience' => '8 years teaching CS fundamentals',
                'languages' => ['English', 'Arabic', 'Hebrew'],
                'tags' => ['Algorithms', 'Data Structures', 'Machine Learning'],
                'chat_price_cents' => 800,
                'zoom_price_cents' => 3000,
                'timezone' => 'Asia/Jerusalem',
                'verification_status' => 'approved',
                'verified_at' => now(),
                'is_listed' => true,
                'rating_avg' => 4.8,
                'rating_count' => 12,
            ]
        );

        // Local/testing demo only: switch on the provider-plan entitlement for
        // the demo mentor so the seeded marketplace is not empty. In every other
        // environment the plan stays an explicit, admin-only action.
        if (app()->environment(['local', 'testing'])) {
            $mentor->forceFill([
                'provider_plan_active' => true,
                'provider_plan_activated_at' => now(),
            ])->save();
        }

        $profile->availability()->delete();
        foreach ([1, 2, 3, 4] as $weekday) {
            MentorAvailability::create([
                'mentor_profile_id' => $profile->id,
                'weekday' => $weekday,
                'start_time' => '09:00',
                'end_time' => '15:00',
                'slot_minutes' => 30,
            ]);
        }
    }
}
