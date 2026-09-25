<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('google_id')->nullable()->unique()->after('email');
            $table->string('google_avatar_url')->nullable()->after('google_id');
            $table->text('google_refresh_token')->nullable()->after('google_avatar_url');
            $table->text('google_access_token')->nullable()->after('google_refresh_token');
            $table->timestamp('google_token_expires_at')->nullable()->after('google_access_token');
            $table->json('google_scopes')->nullable()->after('google_token_expires_at');
        });

        // Google-only accounts have no local password.
        $connection = Schema::getConnection();
        $driver = $connection->getDriverName();
        if ($driver === 'mysql') {
            $connection->statement('ALTER TABLE users MODIFY password VARCHAR(255) NULL');
        } elseif ($driver === 'pgsql') {
            $connection->statement('ALTER TABLE users ALTER COLUMN password DROP NOT NULL');
        }
        // sqlite already tolerates nulls for testing setups.
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn([
                'google_id',
                'google_avatar_url',
                'google_refresh_token',
                'google_access_token',
                'google_token_expires_at',
                'google_scopes',
            ]);
        });
    }
};
