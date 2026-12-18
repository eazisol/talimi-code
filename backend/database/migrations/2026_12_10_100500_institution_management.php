<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// D-4: institutions become administrator-managed (type, Arabic/Hebrew names, order, enable/disable). Existing rows are kept as they are.
// Columns only. The real Israeli institutions are added by the idempotent command `institutions:ensure-israeli` (and CollegeSeeder).
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('colleges', function (Blueprint $t) {
            if (! Schema::hasColumn('colleges', 'name_ar')) {
                $t->string('name_ar', 160)->nullable();
                $t->string('name_he', 160)->nullable();
                $t->string('type', 16)->default('university'); // university | college | other
                $t->boolean('is_active')->default(true);
                $t->unsignedInteger('sort_order')->default(0);
                $t->boolean('names_reviewed')->default(false);
            }
        });
    }

    public function down(): void
    {
        Schema::table('colleges', function (Blueprint $t) {
            foreach (['name_ar', 'name_he', 'type', 'is_active', 'sort_order', 'names_reviewed'] as $c) {
                if (Schema::hasColumn('colleges', $c)) {
                    $t->dropColumn($c);
                }
            }
        });
    }
};
