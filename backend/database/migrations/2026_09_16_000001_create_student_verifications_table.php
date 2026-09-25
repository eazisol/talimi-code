<?php

use App\Models\Plan;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('student_verifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->onDelete('cascade');
            $table->string('proof_path');
            $table->string('proof_mime')->nullable();
            $table->enum('status', ['pending', 'approved', 'rejected'])->default('pending');
            $table->string('rejection_reason')->nullable();
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'status']);
        });

        Schema::table('plans', function (Blueprint $table) {
            $table->unsignedInteger('verified_price_cents')->nullable()->after('price_cents');
        });

        // Student plan: $25/m standard, $20/m for verified students.
        Plan::where('code', 'student')->update([
            'price_cents' => 2500,
            'verified_price_cents' => 2000,
        ]);
    }

    public function down(): void
    {
        Schema::table('plans', function (Blueprint $table) {
            $table->dropColumn('verified_price_cents');
        });
        Schema::dropIfExists('student_verifications');
    }
};
