<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// D-1..D-3: administrator-managed onboarding forms (student and provider), custom answers, and the provider profession list.
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('onboarding_fields')) {
            Schema::create('onboarding_fields', function (Blueprint $t) {
                $t->id();
                $t->string('audience', 10); // student | provider
                $t->string('key', 60);
                $t->string('type', 16); // text|textarea|number|date|select|multiselect|radio|checkbox  (core: country|institution|major|year)
                $t->boolean('core')->default(false); // maps to a real account column; label/order/required editable, never removable
                $t->boolean('locked')->default(false); // essential: always on and required (cannot be switched off or made optional)
                $t->string('target', 40)->nullable(); // users column for core fields
                $t->json('labels'); // {"en","ar","he"}
                $t->json('help')->nullable();
                $t->json('options')->nullable(); // [{"value":"x","labels":{"en","ar","he"}}]
                $t->boolean('required')->default(false);
                $t->boolean('enabled')->default(true);
                $t->unsignedInteger('sort_order')->default(0);
                $t->timestamps();
                $t->unique(['audience', 'key']);
            });
        }
        if (! Schema::hasTable('onboarding_answers')) {
            Schema::create('onboarding_answers', function (Blueprint $t) {
                $t->id();
                $t->foreignId('user_id')->constrained()->cascadeOnDelete();
                $t->foreignId('field_id')->constrained('onboarding_fields')->cascadeOnDelete();
                $t->json('value')->nullable();
                $t->timestamps();
                $t->unique(['user_id', 'field_id']);
            });
        }
        if (! Schema::hasTable('provider_professions')) {
            Schema::create('provider_professions', function (Blueprint $t) {
                $t->id();
                $t->string('key', 60)->unique();
                $t->string('name_en', 80);
                $t->string('name_ar', 80)->nullable();
                $t->string('name_he', 80)->nullable();
                $t->boolean('enabled')->default(false);
                $t->boolean('regulated')->default(false); // needs credential verification before it may be enabled
                $t->unsignedInteger('sort_order')->default(0);
                $t->timestamps();
            });
        }

        $now = now();
        $core = [
            ['country', 'text', 'country', ['en' => 'Country', 'ar' => 'الدولة', 'he' => 'מדינה'], true, true, 10],
            ['institution', 'institution', 'college_id', ['en' => 'Institution', 'ar' => 'المؤسسة التعليمية', 'he' => 'מוסד לימודים'], true, false, 20],
            ['major', 'major', 'major_id', ['en' => 'Major', 'ar' => 'التخصص', 'he' => 'תחום לימוד'], true, false, 30],
            ['year', 'year', 'study_year', ['en' => 'Academic year', 'ar' => 'السنة الدراسية', 'he' => 'שנת לימודים'], true, false, 40],
        ];
        foreach ($core as [$key, $type, $target, $labels, $required, $locked, $order]) {
            DB::table('onboarding_fields')->insertOrIgnore(['audience' => 'student', 'key' => $key, 'type' => $type, 'core' => true, 'locked' => $locked, 'target' => $target, 'labels' => json_encode($labels, JSON_UNESCAPED_UNICODE), 'required' => $required, 'enabled' => true, 'sort_order' => $order, 'created_at' => $now, 'updated_at' => $now]);
        }
        $professions = [
            ['tutor', 'Tutor', 'مدرّس خصوصي', 'מורה פרטי', true, false, 10],
            ['academic_adviser', 'Academic adviser', 'مرشد أكاديمي', 'יועץ אקדמי', true, false, 20],
            ['psychologist', 'Psychologist', 'أخصائي نفسي', 'פסיכולוג', false, true, 30],
        ];
        foreach ($professions as [$key, $en, $ar, $he, $enabled, $regulated, $order]) {
            DB::table('provider_professions')->insertOrIgnore(['key' => $key, 'name_en' => $en, 'name_ar' => $ar, 'name_he' => $he, 'enabled' => $enabled, 'regulated' => $regulated, 'sort_order' => $order, 'created_at' => $now, 'updated_at' => $now]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('onboarding_answers');
        Schema::dropIfExists('onboarding_fields');
        Schema::dropIfExists('provider_professions');
    }
};
