<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\AdminSeeder;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** `php artisan db:seed` on a production host must not create well-known accounts. */
class B5InfraSeederSafetyTest extends TestCase
{
    use RefreshDatabase;

    private function setAdminPassword(?string $value): void
    {
        unset($_ENV['ADMIN_SEED_PASSWORD'], $_SERVER['ADMIN_SEED_PASSWORD']);
        putenv('ADMIN_SEED_PASSWORD');
        if ($value !== null) {
            $_ENV['ADMIN_SEED_PASSWORD'] = $_SERVER['ADMIN_SEED_PASSWORD'] = $value;
            putenv('ADMIN_SEED_PASSWORD='.$value);
        }
        Env::enablePutenv();
    }

    protected function tearDown(): void
    {
        $this->setAdminPassword(null);
        parent::tearDown();
    }

    public function test_production_seed_creates_no_demo_accounts_and_no_default_admin(): void
    {
        $this->setAdminPassword(null);
        $this->app['env'] = 'production';

        (new DatabaseSeeder)->setContainer($this->app)->__invoke();

        $this->assertDatabaseMissing('users', ['email' => 'demo@talimi.app']);
        $this->assertDatabaseMissing('users', ['email' => 'mentor@talimi.app']);
        $this->assertDatabaseMissing('users', ['email' => 'admin@talimi.co']);
        $this->assertGreaterThan(0, \App\Models\Plan::count(), 'reference data is still seeded');
    }

    public function test_production_admin_is_created_only_with_an_explicit_password(): void
    {
        $this->setAdminPassword('S3cure-Staging-Pass!');
        $this->app['env'] = 'production';

        (new AdminSeeder)->setContainer($this->app)->__invoke();

        $admin = User::where('email', 'admin@talimi.co')->firstOrFail();
        $this->assertSame('admin', $admin->role);
        $this->assertTrue(Hash::check('S3cure-Staging-Pass!', $admin->password));
        $this->assertFalse(Hash::check('Admin@12345', $admin->password));
    }

    public function test_local_seed_keeps_the_dev_conveniences(): void
    {
        $this->setAdminPassword(null);

        (new AdminSeeder)->setContainer($this->app)->__invoke();

        $this->assertTrue(Hash::check('Admin@12345', User::where('email', 'admin@talimi.co')->firstOrFail()->password));
    }
}
