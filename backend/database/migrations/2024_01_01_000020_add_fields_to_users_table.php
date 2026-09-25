<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('phone')->nullable()->after('email');
            $table->enum('role', ['student', 'mentor', 'admin'])->default('student')->after('password');
            $table->enum('locale', ['en', 'he', 'ar'])->default('en')->after('role');
            $table->string('country')->nullable()->after('locale');
            $table->foreignId('college_id')->nullable()->constrained()->after('country');
            $table->foreignId('major_id')->nullable()->constrained()->after('college_id');
            $table->tinyInteger('study_year')->nullable()->after('major_id');
            $table->string('avatar_path')->nullable()->after('study_year');
            $table->tinyInteger('level')->default(1)->after('avatar_path');
            $table->enum('status', ['active', 'suspended'])->default('active')->after('level');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn([
                'phone', 'role', 'locale', 'country', 'college_id', 'major_id',
                'study_year', 'avatar_path', 'level', 'status'
            ]);
        });
    }
};
