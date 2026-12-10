<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// Admin-managed plans: lifecycle status, EN/AR/HE text, USD/ILS prices, trial and discounts. Additive; every existing plan stays active and unchanged.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plans', function (Blueprint $t) {
            if (! Schema::hasColumn('plans', 'status')) {
                $t->string('status', 12)->default('active')->index(); // draft | active | archived
            }
            if (! Schema::hasColumn('plans', 'translations')) {
                $t->json('translations')->nullable(); // {"ar":{"name","description","highlights"},"he":{...}}
            }
            if (! Schema::hasColumn('plans', 'prices')) {
                $t->json('prices')->nullable(); // {"USD":{"month":cents,"year":cents},"ILS":{...}}; empty = not priced yet
            }
            if (! Schema::hasColumn('plans', 'trial_days')) {
                $t->unsignedSmallInteger('trial_days')->default(0);
                $t->boolean('trial_requires_card')->default(false);
            }
            if (! Schema::hasColumn('plans', 'annual_discount_percent')) {
                $t->decimal('annual_discount_percent', 5, 2)->default(0);
                $t->decimal('verified_student_discount_percent', 5, 2)->default(0);
            }
            if (! Schema::hasColumn('plans', 'community_access')) {
                $t->boolean('community_access')->default(true);
            }
        });
    }

    public function down(): void
    {
        Schema::table('plans', function (Blueprint $t) {
            foreach (['status', 'translations', 'prices', 'trial_days', 'trial_requires_card', 'annual_discount_percent', 'verified_student_discount_percent', 'community_access'] as $c) {
                if (Schema::hasColumn('plans', $c)) {
                    $t->dropColumn($c);
                }
            }
        });
    }
};
