<?php

namespace Tests\Feature;

use App\Models\AppNotification;
use App\Models\Conversation;
use App\Models\FlashcardDeck;
use App\Models\Folder;
use App\Models\ForumThread;
use App\Models\MentorProfile;
use App\Models\MentorSession;
use App\Models\SupportReport;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Batch 11 authorization and ownership matrix: guest -> 401, wrong role -> 403,
 * another user's object -> 403/404, owner -> 2xx.
 */
class B11AuthorizationMatrixTest extends TestCase
{
    use RefreshDatabase;

    private int $n = 0;

    private function user(string $role = 'student', bool $plan = false): User
    {
        $this->n++;
        $u = User::create(['name' => ucfirst($role).$this->n, 'email' => "{$role}{$this->n}@example.com", 'password' => 'password', 'role' => $role]);
        if ($plan) {
            $u->forceFill(['provider_plan_active' => true, 'provider_plan_activated_at' => now()])->save();
        }

        return $u->fresh();
    }

    private function provider(): array
    {
        $u = $this->user('mentor', true);
        $p = MentorProfile::create([
            'user_id' => $u->id, 'slug' => 'm-'.$u->id, 'profession' => 'Tutor',
            'verification_status' => 'approved', 'is_listed' => true, 'timezone' => 'UTC',
        ]);

        return [$u, $p];
    }

    private function mkSession(User $mentor, MentorProfile $p, User $student, string $status = 'pending'): MentorSession
    {
        return MentorSession::create([
            'mentor_profile_id' => $p->id, 'mentor_id' => $mentor->id, 'student_id' => $student->id,
            'type' => 'chat', 'status' => $status, 'scheduled_at' => now()->addDays(2), 'duration_minutes' => 30,
            'timezone' => 'UTC', 'price_cents' => 1000,
        ]);
    }

    public function test_every_admin_route_rejects_guest_student_and_mentor(): void
    {
        $student = $this->user('student');
        [$mentor] = $this->provider();
        $routes = collect(app('router')->getRoutes()->getRoutes())
            ->filter(fn ($r) => str_starts_with($r->uri(), 'api/v1/admin/') || $r->uri() === 'api/v1/admin');
        $this->assertGreaterThan(40, $routes->count());

        foreach ($routes as $route) {
            $uri = '/'.preg_replace('/\{[^}]+\}/', '1', $route->uri());
            $method = collect($route->methods())->first(fn ($m) => ! in_array($m, ['HEAD'], true));

            // The default API throttle (60 requests a minute per user) would otherwise trip once the admin
            // surface has more than ~60 routes; this test is about authorization, not rate limiting.
            \Illuminate\Support\Facades\Cache::flush();
            $this->app["auth"]->forgetGuards();
            $this->json($method, $uri)->assertStatus(401);
            $this->actingAs($student)->json($method, $uri)->assertStatus(403);
            $this->actingAs($mentor)->json($method, $uri)->assertStatus(403);
        }
    }

    public function test_impersonation_and_user_admin_actions_are_admin_only(): void
    {
        $student = $this->user('student');
        $other = $this->user('student');
        $this->actingAs($student)->postJson("/api/v1/admin/users/{$other->id}/impersonate")->assertForbidden();
        $this->actingAs($student)->putJson("/api/v1/admin/users/{$student->id}", ['role' => 'admin'])->assertForbidden();
        $this->assertSame('student', $student->fresh()->role);
        $this->actingAs($student)->getJson('/api/v1/admin/impersonation-logs')->assertForbidden();
    }

    public function test_profile_update_cannot_mass_assign_role_status_or_plan(): void
    {
        $student = $this->user('student');
        $this->actingAs($student)->putJson('/api/v1/profile', [
            'name' => 'New Name', 'role' => 'admin', 'status' => 'suspended', 'provider_plan_active' => true,
            'email' => 'x@evil.test', 'level' => 'pro',
        ])->assertOk();
        $fresh = $student->fresh();
        $this->assertSame('New Name', $fresh->name);
        $this->assertSame('student', $fresh->role);
        $this->assertSame('active', $fresh->status);
        $this->assertFalse((bool) $fresh->provider_plan_active);
        $this->assertSame($student->email, $fresh->email);

        $this->actingAs($student)->postJson('/api/v1/auth/onboarding', [
            'country' => 'IL', 'locale' => 'en', 'role' => 'admin',
        ]);
        $this->assertSame('student', $student->fresh()->role);
    }

    public function test_register_cannot_create_admin(): void
    {
        $this->postJson('/api/v1/auth/register', [
            'name' => 'Evil', 'email' => 'evil@example.com', 'password' => 'password123', 'password_confirmation' => 'password123', 'role' => 'admin',
        ])->assertStatus(422);
        $this->assertDatabaseMissing('users', ['email' => 'evil@example.com', 'role' => 'admin']);
    }

    public function test_mentor_routes_are_provider_only_and_guest_blocked(): void
    {
        $student = $this->user('student');
        $routes = [
            ['GET', '/api/v1/mentor/profile'], ['PUT', '/api/v1/mentor/profile'],
            ['GET', '/api/v1/mentor/availability'], ['PUT', '/api/v1/mentor/availability'],
            ['POST', '/api/v1/mentor/availability/exceptions'], ['DELETE', '/api/v1/mentor/availability/exceptions/1'],
            ['GET', '/api/v1/mentor/earnings'], ['GET', '/api/v1/mentor/earnings/summary'],
            ['GET', '/api/v1/mentor/students'], ['POST', '/api/v1/mentor/profile/certificate'],
        ];
        foreach ($routes as [$m, $u]) {
            $this->app["auth"]->forgetGuards();
            $this->json($m, $u)->assertStatus(401);
            $payload = match (true) {
                $m === 'PUT' && str_ends_with($u, '/availability') => ['rules' => []],
                $u === '/api/v1/mentor/availability/exceptions' => ['date' => '2030-01-01'],
                str_ends_with($u, '/certificate') => ['certificate' => \Illuminate\Http\UploadedFile::fake()->create('c.pdf', 10, 'application/pdf')],
                default => [],
            };
            $this->actingAs($student)->json($m, $u, $payload)->assertForbidden();
        }
        $this->assertDatabaseCount('mentor_profiles', 0);
    }

    public function test_unapproved_or_plan_inactive_provider_cannot_use_paid_features(): void
    {
        $noPlan = $this->user('mentor', false);
        foreach (['/api/v1/mentor/earnings', '/api/v1/mentor/earnings/summary', '/api/v1/mentor/students', '/api/v1/mentor/availability'] as $u) {
            $this->actingAs($noPlan)->getJson($u)->assertForbidden();
        }
    }

    public function test_mentor_students_lists_only_own_students_and_earnings_only_own(): void
    {
        [$m1, $p1] = $this->provider();
        [$m2, $p2] = $this->provider();
        $s1 = $this->user('student');
        $s2 = $this->user('student');
        $this->mkSession($m1, $p1, $s1, 'completed');
        $this->mkSession($m2, $p2, $s2, 'completed');

        $res = $this->actingAs($m1)->getJson('/api/v1/mentor/students')->assertOk();
        $ids = collect($res->json('data'))->pluck('id')->all();
        $this->assertSame([$s1->id], $ids);

        $earn = $this->actingAs($m1)->getJson('/api/v1/mentor/earnings')->assertOk();
        $this->assertCount(1, $earn->json('data'));
        $this->assertStringNotContainsString($s2->email, $earn->getContent());
    }

    public function test_no_endpoint_lists_students_to_anyone(): void
    {
        // Client feedback C-1 (privacy): the community student directory was removed, not only hidden.
        [$m] = $this->provider();
        $student = $this->user('student');
        $admin = $this->user('admin');
        foreach (['/api/v1/students', '/api/v1/students?q=a', '/api/v1/community/students'] as $url) {
            $this->getJson($url)->assertNotFound();
            $this->actingAs($m)->getJson($url)->assertNotFound();
            $this->actingAs($student)->getJson($url)->assertNotFound();
            $this->actingAs($admin)->getJson($url)->assertNotFound();
        }
    }

    public function test_session_actions_matrix(): void
    {
        [$m, $p] = $this->provider();
        $student = $this->user('student');
        $stranger = $this->user('student');
        [$otherMentor] = $this->provider();
        $s = $this->mkSession($m, $p, $student);

        $this->getJson("/api/v1/sessions/{$s->id}")->assertStatus(401);
        $this->postJson("/api/v1/sessions/{$s->id}", ['action' => 'accept'])->assertStatus(401);

        foreach ([$stranger, $otherMentor] as $who) {
            $this->actingAs($who)->getJson("/api/v1/sessions/{$s->id}")->assertForbidden();
            foreach (['accept', 'decline', 'cancel', 'complete'] as $a) {
                $this->actingAs($who)->postJson("/api/v1/sessions/{$s->id}", ['action' => $a])->assertForbidden();
            }
            $this->actingAs($who)->postJson("/api/v1/sessions/{$s->id}/share-link", ['meeting_url' => 'https://meet.example.com/x'])->assertForbidden();
        }

        foreach (['accept', 'decline', 'complete'] as $a) {
            $this->actingAs($student)->postJson("/api/v1/sessions/{$s->id}", ['action' => $a])->assertForbidden();
        }
        $this->actingAs($student)->postJson("/api/v1/sessions/{$s->id}/share-link", ['meeting_url' => 'https://meet.example.com/x'])->assertForbidden();
        $this->assertSame('pending', $s->fresh()->status);

        $this->actingAs($m)->postJson("/api/v1/sessions/{$s->id}", ['action' => 'accept'])->assertOk();
        $this->actingAs($m)->getJson("/api/v1/sessions/{$s->id}")->assertOk();
        $this->actingAs($student)->getJson("/api/v1/sessions/{$s->id}")->assertOk();
        $this->actingAs($student)->postJson("/api/v1/sessions/{$s->id}", ['action' => 'cancel'])->assertOk();
    }

    public function test_sessions_list_scope_cannot_expose_other_users_sessions(): void
    {
        [$m, $p] = $this->provider();
        $student = $this->user('student');
        $stranger = $this->user('student');
        $this->mkSession($m, $p, $student);
        $this->assertCount(0, $this->actingAs($stranger)->getJson('/api/v1/sessions?scope=mentor')->json('data'));
        $this->assertCount(0, $this->actingAs($stranger)->getJson('/api/v1/sessions')->json('data'));
    }

    public function test_conversation_idor(): void
    {
        [$m, $p] = $this->provider();
        $student = $this->user('student');
        $stranger = $this->user('student');
        $c = Conversation::create(['student_id' => $student->id, 'mentor_id' => $m->id, 'mentor_profile_id' => $p->id]);

        $this->getJson("/api/v1/conversations/{$c->id}")->assertStatus(401);
        $this->actingAs($stranger)->getJson("/api/v1/conversations/{$c->id}")->assertForbidden();
        $this->actingAs($stranger)->getJson("/api/v1/conversations/{$c->id}/poll")->assertForbidden();
        $this->actingAs($stranger)->postJson("/api/v1/conversations/{$c->id}/messages", ['body' => 'hi'])->assertForbidden();
        $this->actingAs($student)->getJson("/api/v1/conversations/{$c->id}")->assertOk();
        $this->assertCount(0, $this->actingAs($stranger)->getJson('/api/v1/conversations')->json('data') ?? []);
    }

    public function test_notification_idor(): void
    {
        $a = $this->user('student');
        $b = $this->user('student');
        $n = AppNotification::create(['user_id' => $a->id, 'type' => 't', 'title' => 'x']);
        $this->postJson("/api/v1/notifications/{$n->id}/read")->assertStatus(401);
        $this->actingAs($b)->postJson("/api/v1/notifications/{$n->id}/read")->assertNotFound();
        $this->assertNull($n->fresh()->read_at);
        $this->actingAs($a)->postJson("/api/v1/notifications/{$n->id}/read")->assertOk();
    }

    public function test_folder_deck_card_idor(): void
    {
        $a = $this->user('student');
        $b = $this->user('student');
        $folder = Folder::create(['user_id' => $a->id, 'name' => 'F']);
        $deck = FlashcardDeck::create(['user_id' => $a->id, 'name' => 'D']);
        $card = $deck->flashcards()->create(['front' => 'q', 'back' => 'a']);

        $this->getJson("/api/v1/folders/{$folder->id}")->assertStatus(401);
        $this->actingAs($b)->getJson("/api/v1/folders/{$folder->id}")->assertNotFound();
        $this->actingAs($b)->putJson("/api/v1/folders/{$folder->id}", ['name' => 'Z'])->assertNotFound();
        $this->actingAs($b)->deleteJson("/api/v1/folders/{$folder->id}")->assertNotFound();
        $this->actingAs($b)->getJson("/api/v1/folders/{$folder->id}/items")->assertNotFound();
        $this->actingAs($b)->getJson("/api/v1/decks/{$deck->id}")->assertNotFound();
        $this->actingAs($b)->postJson("/api/v1/decks/{$deck->id}/cards", ['front' => 'x', 'back' => 'y'])->assertNotFound();
        $this->actingAs($b)->putJson("/api/v1/cards/{$card->id}", ['front' => 'x', 'back' => 'y'])->assertNotFound();
        $this->actingAs($b)->deleteJson("/api/v1/cards/{$card->id}")->assertNotFound();
        $this->assertSame('F', $folder->fresh()->name);
        $this->actingAs($a)->getJson("/api/v1/folders/{$folder->id}")->assertOk();
        $this->actingAs($a)->getJson("/api/v1/decks/{$deck->id}")->assertOk();
    }

    public function test_forum_ownership_and_moderation_rules(): void
    {
        $a = $this->user('student');
        $b = $this->user('student');
        $t = ForumThread::create(['user_id' => $a->id, 'title' => 'T', 'category' => 'qa', 'body' => 'body text here', 'status' => 'published']);
        $hidden = ForumThread::create(['user_id' => $a->id, 'title' => 'H', 'category' => 'qa', 'body' => 'body text here', 'status' => 'hidden']);

        $this->deleteJson("/api/v1/forum/threads/{$t->id}")->assertStatus(401);
        $this->actingAs($b)->putJson("/api/v1/forum/threads/{$t->id}", ['title' => 'hacked title', 'body' => 'hacked body text', 'category' => 'qa'])->assertForbidden();
        $this->actingAs($b)->deleteJson("/api/v1/forum/threads/{$t->id}")->assertForbidden();
        $this->actingAs($b)->getJson("/api/v1/forum/threads/{$hidden->id}")->assertNotFound();
        $this->actingAs($b)->postJson("/api/v1/forum/threads/{$hidden->id}/replies", ['body' => 'hello there'])->assertNotFound();
        $this->assertNotNull($t->fresh());
    }

    public function test_support_report_screenshot_is_admin_only_and_reports_not_listable_by_users(): void
    {
        $a = $this->user('student');
        $r = SupportReport::create(['user_id' => $a->id, 'description' => 'something broke here', 'status' => 'open']);
        $this->actingAs($a)->getJson("/api/v1/admin/support-reports/{$r->id}/screenshot")->assertForbidden();
        $this->actingAs($a)->putJson("/api/v1/admin/support-reports/{$r->id}", ['status' => 'closed'])->assertForbidden();
        $this->actingAs($a)->getJson('/api/v1/support/reports')->assertStatus(405);
    }

    public function test_book_file_requires_signature_and_download_is_owner_only(): void
    {
        $a = $this->user('student');
        $b = $this->user('student');
        $book = \App\Models\Book::create(['user_id' => $a->id, 'title' => 'B', 'file_path' => 'books/x.pdf', 'file_size' => 1, 'mime' => 'application/pdf']);
        $this->getJson("/api/v1/books/{$book->id}/file")->assertStatus(403);
        $this->actingAs($b)->getJson("/api/v1/books/{$book->id}/download")->assertNotFound();
        $this->actingAs($b)->getJson("/api/v1/books/{$book->id}")->assertNotFound();
        $this->app["auth"]->forgetGuards();
        $this->getJson("/api/v1/books/{$book->id}/download")->assertStatus(401);
    }

    public function test_public_endpoints_hide_unlisted_and_drafts(): void
    {
        [$m, $p] = $this->provider();
        $p->update(['is_listed' => false]);
        $this->getJson("/api/v1/mentors/{$p->slug}")->assertNotFound();
        $this->getJson("/api/v1/mentors/{$p->slug}/slots")->assertNotFound();
        $this->getJson("/api/v1/mentors/{$p->slug}/reviews")->assertNotFound();
        $this->assertStringNotContainsString($p->slug, $this->getJson('/api/v1/mentors')->getContent());

        $this->getJson('/api/v1/public/summaries/1')->assertNotFound();
        $this->getJson('/api/v1/public/shared/nope')->assertNotFound();
    }

    public function test_admin_cannot_demote_self_or_remove_last_admin_and_cannot_impersonate_admins(): void
    {
        $admin = $this->user('admin');
        $other = $this->user('admin');
        $this->actingAs($admin)->putJson("/api/v1/admin/users/{$admin->id}", ['role' => 'student'])->assertStatus(422);
        $this->actingAs($admin)->deleteJson("/api/v1/admin/users/{$admin->id}")->assertStatus(422);
        $this->actingAs($admin)->postJson("/api/v1/admin/users/{$other->id}/impersonate")->assertForbidden();
        $this->assertSame('admin', $admin->fresh()->role);
    }
}
