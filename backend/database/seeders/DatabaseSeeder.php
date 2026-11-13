<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // Reference data is safe everywhere.
        $this->call([
            PlanSeeder::class,
            CollegeSeeder::class,
            ChatbotOptionSeeder::class,
        ]);

        // Demo accounts use well-known passwords ("password"): never create them in production.
        if (! app()->environment('production')) {
            $this->call([
                DemoStudentSeeder::class,
                MentorSeeder::class,
            ]);
        }

        // The admin account is created everywhere, but in production only with an explicit
        // ADMIN_SEED_PASSWORD (see AdminSeeder).
        $this->call(AdminSeeder::class);
    }
}
