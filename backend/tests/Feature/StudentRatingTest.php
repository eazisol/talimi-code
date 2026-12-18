<?php

namespace Tests\Feature;

use App\Models\MentorProfile;
use App\Models\MentorSession;
use App\Models\StudentRating;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StudentRatingTest extends TestCase
{
    use RefreshDatabase;

    private function setupSession(string $status = 'completed'): array
    {
        $m = User::create(['name' => 'M', 'email' => 'm@example.com', 'password' => 'password', 'role' => 'mentor']);
        $s = User::create(['name' => 'S', 'email' => 's@example.com', 'password' => 'password']);
        $o = User::create(['name' => 'O', 'email' => 'o@example.com', 'password' => 'password']);
        $p = MentorProfile::create(['user_id' => $m->id, 'slug' => 'm-sr', 'profession' => 'Tutor', 'field' => 'Math', 'verification_status' => 'approved', 'is_listed' => true]);
        $sess = MentorSession::create(['mentor_profile_id' => $p->id, 'mentor_id' => $m->id, 'student_id' => $s->id, 'type' => 'zoom', 'status' => $status,
            'scheduled_at' => now()->subDay(), 'duration_minutes' => 30, 'timezone' => 'Asia/Jerusalem', 'price_cents' => 1000]);

        return [$m, $s, $o, $sess];
    }

    public function test_provider_rates_student_after_completed_session_and_can_edit(): void
    {
        [$m, , , $sess] = $this->setupSession();
        $this->actingAs($m)->postJson("/api/v1/sessions/{$sess->id}/student-rating", ['rating' => 4, 'comment' => 'Prepared'])->assertCreated();
        $this->actingAs($m)->postJson("/api/v1/sessions/{$sess->id}/student-rating", ['rating' => 5])->assertOk()->assertJsonPath('data.rating', 5);
        $this->assertSame(1, StudentRating::count());
    }

    public function test_uncompleted_session_student_and_outsider_are_refused(): void
    {
        [$m, , , $open] = $this->setupSession('confirmed');
        $this->actingAs($m)->postJson("/api/v1/sessions/{$open->id}/student-rating", ['rating' => 4])->assertStatus(422);

        $done = MentorSession::create(['mentor_profile_id' => $open->mentor_profile_id, 'mentor_id' => $m->id, 'student_id' => $open->student_id,
            'type' => 'zoom', 'status' => 'completed', 'scheduled_at' => now()->subDays(2), 'duration_minutes' => 30,
            'timezone' => 'Asia/Jerusalem', 'price_cents' => 1000]);
        $s = User::find($open->student_id);
        $o = User::where('email', 'o@example.com')->first();
        $this->actingAs($s)->postJson("/api/v1/sessions/{$done->id}/student-rating", ['rating' => 4])->assertForbidden();
        $this->actingAs($o)->postJson("/api/v1/sessions/{$done->id}/student-rating", ['rating' => 4])->assertNotFound();
        $this->actingAs($m)->postJson("/api/v1/sessions/{$done->id}/student-rating", ['rating' => 9])->assertStatus(422);
    }

    public function test_student_never_sees_the_rating_but_the_provider_does(): void
    {
        [$m, $s, , $sess] = $this->setupSession();
        $this->actingAs($m)->postJson("/api/v1/sessions/{$sess->id}/student-rating", ['rating' => 2, 'comment' => 'Late'])->assertCreated();
        $this->actingAs($s)->getJson("/api/v1/sessions/{$sess->id}/student-rating")->assertOk()->assertJsonPath('data', null);
        $this->actingAs($m)->getJson("/api/v1/sessions/{$sess->id}/student-rating")->assertJsonPath('data.rating', 2);
        // no configuration can expose it to the student any more
        config(['ratings.provider_to_student_visible_to_student' => true]);
        $this->actingAs($s)->getJson("/api/v1/sessions/{$sess->id}/student-rating")->assertJsonPath('data', null);
    }

    public function test_only_authorized_providers_and_never_students_or_other_providers_see_a_students_ratings(): void
    {
        [$m, $s, $o, $sess] = $this->setupSession();
        $this->actingAs($m)->postJson("/api/v1/sessions/{$sess->id}/student-rating", ['rating' => 3, 'comment' => 'Okay'])->assertCreated();

        // a second provider who also has a session with this student is authorized and does not learn who rated
        $m2 = User::create(['name' => 'M2', 'email' => 'm2@example.com', 'password' => 'password', 'role' => 'mentor']);
        $p2 = MentorProfile::create(['user_id' => $m2->id, 'slug' => 'm2-sr', 'profession' => 'Tutor', 'field' => 'Physics', 'verification_status' => 'approved', 'is_listed' => true]);
        MentorSession::create(['mentor_profile_id' => $p2->id, 'mentor_id' => $m2->id, 'student_id' => $s->id, 'type' => 'zoom', 'status' => 'upcoming',
            'scheduled_at' => now()->addDay(), 'duration_minutes' => 30, 'timezone' => 'Asia/Jerusalem', 'price_cents' => 1000]);
        $r = $this->actingAs($m2)->getJson("/api/v1/mentor/students/{$s->id}/ratings")->assertOk();
        $r->assertJsonPath('data.count', 1)->assertJsonPath('data.ratings.0.mine', false);
        $this->assertStringNotContainsString('provider_user_id', json_encode($r->json()));

        // an unrelated provider, a student and a guest are refused
        $m3 = User::create(['name' => 'M3', 'email' => 'm3@example.com', 'password' => 'password', 'role' => 'mentor']);
        $this->actingAs($m3)->getJson("/api/v1/mentor/students/{$s->id}/ratings")->assertStatus(404);
        $this->actingAs($s)->getJson("/api/v1/mentor/students/{$s->id}/ratings")->assertForbidden();
        $this->actingAs($o)->getJson("/api/v1/mentor/students/{$s->id}/ratings")->assertForbidden();
    }
}
