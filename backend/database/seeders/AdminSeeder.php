<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class AdminSeeder extends Seeder
{
    public function run(): void
    {
        $email = env('ADMIN_SEED_EMAIL', 'admin@talimi.co');
        $password = env('ADMIN_SEED_PASSWORD', 'Admin@12345');

        User::updateOrCreate(
            ['email' => $email],
            [
                'name' => env('ADMIN_SEED_NAME', 'Talimi Admin'),
                'password' => Hash::make($password),
                'role' => 'admin',
                'locale' => 'en',
                'country' => 'Israel',
                'status' => 'active',
                'email_verified_at' => now(),
            ]
        );

        $this->command?->info("Admin ready: {$email} / {$password}");
    }
}
