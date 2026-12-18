<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Free plan policy (#15, client decision 2026-11-27): at most 3 lectures per week and at most 120 minutes per lecture.
 *
 *  - `lecture_quota_slots` records which lecture holds which weekly slot. The UNIQUE (user, week, slot) key is what makes the
 *    reservation atomic: two simultaneous uploads cannot both take slot 3, whatever the database. A lecture holds at most one slot
 *    (UNIQUE lecture_id), so a retry of the same lecture never consumes another one.
 *  - `lectures.audio_sha256` lets the server recognise an accidental double submission of the same file.
 *  - The Free plan row gets `uploads_per_week` = 3 (its 120-minute-per-lecture cap is already `max_lecture_minutes`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lecture_quota_slots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->date('week_start');
            $table->unsignedSmallInteger('slot');
            $table->foreignId('lecture_id')->nullable()->unique()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->unique(['user_id', 'week_start', 'slot']);
            $table->index(['user_id', 'week_start']);
        });

        Schema::table('lectures', function (Blueprint $table) {
            $table->string('audio_sha256', 64)->nullable()->after('audio_size');
            $table->index(['user_id', 'audio_sha256']);
        });

        $free = DB::table('plans')->where('code', 'free')->first();
        if ($free) {
            $features = json_decode((string) $free->features, true) ?: [];
            $features['uploads_per_week'] = 3;
            $features['max_lecture_minutes'] = 120;
            DB::table('plans')->where('id', $free->id)->update(['features' => json_encode($features)]);
        }
    }

    public function down(): void
    {
        // MySQL drops the foreign key's own index once a composite index starting with user_id exists, so the foreign key
        // now depends on that composite index (error 1553 when it is dropped). Give the key its own index first; the check
        // keeps a rollback -> re-apply -> rollback cycle from trying to create it twice (error 1061).
        if (! Schema::hasIndex('lectures', 'lectures_user_id_index')) {
            Schema::table('lectures', fn (Blueprint $table) => $table->index('user_id', 'lectures_user_id_index'));
        }

        Schema::table('lectures', function (Blueprint $table) {
            $table->dropIndex(['user_id', 'audio_sha256']);
            $table->dropColumn('audio_sha256');
        });
        Schema::dropIfExists('lecture_quota_slots');

        $free = DB::table('plans')->where('code', 'free')->first();
        if ($free) {
            $features = json_decode((string) $free->features, true) ?: [];
            unset($features['uploads_per_week']);
            DB::table('plans')->where('id', $free->id)->update(['features' => json_encode($features)]);
        }
    }
};
