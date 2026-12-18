<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// M4-12: a provider's voluntary gender detail may only feed an assistant recommendation when the provider gave a SPECIFIC, revocable consent.
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('mentor_profiles') && ! Schema::hasColumn('mentor_profiles', 'gender_consent_at')) {
            Schema::table('mentor_profiles', fn (Blueprint $t) => $t->timestamp('gender_consent_at')->nullable());
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('mentor_profiles', 'gender_consent_at')) {
            Schema::table('mentor_profiles', fn (Blueprint $t) => $t->dropColumn('gender_consent_at'));
        }
    }
};
