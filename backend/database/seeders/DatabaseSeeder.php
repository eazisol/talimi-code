<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $this->call([
            PlanSeeder::class,
            CollegeSeeder::class,
            DemoStudentSeeder::class,
            MentorSeeder::class,
            AdminSeeder::class,
            ChatbotOptionSeeder::class,

        ]);
    }
}
