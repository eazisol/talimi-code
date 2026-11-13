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
        $password = env('ADMIN_SEED_PASSWORD');
        $production = app()->environment('production');

        if (blank($password)) {
            if ($production) {
                // No built-in default password on a production host.
                $this->command?->warn('AdminSeeder skipped: set ADMIN_SEED_PASSWORD to create the admin account.');

                return;
            }
            $password = 'Admin@12345'; // local/dev convenience only
        }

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

        $this->command?->info($production ? "Admin ready: {$email}" : "Admin ready: {$email} / {$password}");
    }
}
