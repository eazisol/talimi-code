<?php

namespace Tests\Feature;

use App\Models\Lecture;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** A-3: PDF/text uploads are outside the weekly recording allowance by default, protected by a separate configurable fair-use limit. */
class DocumentQuotaPolicyTest extends TestCase
{
    use RefreshDatabase;

    private function doc(User $u): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($u)->postJson('/api/v1/documents', ['source_type' => 'manual', 'body' => str_repeat('Newton. ', 50), 'title' => 'N'.uniqid(), 'language' => 'en']);
    }

    private function freeFeatures(array $f): void
    {
        $p = \App\Models\Plan::where('code', 'free')->first();
        $p->update(['features' => $f + (array) $p->features]);
    }

    private function student(): User
    {
        $this->seed(\Database\Seeders\PlanSeeder::class);
        Storage::fake('private');
        Queue::fake();

        return User::create(['name' => 'S', 'email' => 's@example.com', 'password' => 'password', 'role' => 'student']);
    }

    public function test_documents_do_not_use_the_weekly_recording_allowance_by_default(): void
    {
        $u = $this->student();
        $this->freeFeatures(['uploads_per_week' => 1, 'document_ai_per_month' => 50]);
        for ($i = 0; $i < 3; $i++) {
            $this->doc($u)->assertStatus(201);
        }
        $this->assertSame(3, Lecture::where('user_id', $u->id)->count());
        $this->assertSame(0, \App\Models\LectureQuotaSlot::where('user_id', $u->id)->count());
    }

    public function test_the_monthly_fair_use_limit_stops_documents_and_is_configurable(): void
    {
        $u = $this->student();
        $this->freeFeatures(['document_ai_per_month' => 2]);
        $this->doc($u)->assertStatus(201);
        $this->doc($u)->assertStatus(201);
        $this->doc($u)->assertStatus(403)->assertJsonPath('code', 'DOCUMENT_LIMIT_REACHED');
        $this->freeFeatures(['document_ai_per_month' => -1]);
        $this->doc($u)->assertStatus(201);
    }

    public function test_when_an_administrator_counts_documents_they_use_and_respect_the_weekly_allowance(): void
    {
        $u = $this->student();
        config(['services.lectures.count_documents_in_quota' => true]);
        $this->freeFeatures(['uploads_per_week' => 1, 'document_ai_per_month' => -1]);
        $this->doc($u)->assertStatus(201);
        $this->assertSame(1, \App\Models\LectureQuotaSlot::where('user_id', $u->id)->count());
        $this->doc($u)->assertStatus(403)->assertJsonPath('code', 'QUOTA_EXCEEDED');
        $this->assertSame(1, Lecture::where('user_id', $u->id)->count(), 'a refused document must not leave a lecture behind');
    }
}
