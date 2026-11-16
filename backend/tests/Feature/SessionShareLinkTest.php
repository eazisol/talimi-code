<?php

namespace Tests\Feature;

use App\Jobs\SyncSessionToCalendarJob;
use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Models\MentorProfile;
use App\Models\MentorSession;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * G1: a provider manually shares a session's meeting link with the student through the internal chat.
 * Nothing is posted automatically; only the session's provider may share, and only to that session's student.
 */
class SessionShareLinkTest extends TestCase
{
    use RefreshDatabase;

    private const LINK = 'https://zoom.us/j/123456789?pwd=abc';

    private int $n = 0;

    private function user(string $role = 'student', bool $plan = false, ?string $locale = null): User
    {
        $this->n++;
        $u = User::create([
            'name' => ucfirst($role).$this->n,
            'email' => "{$role}{$this->n}@example.com",
            'password' => 'password',
            'role' => $role,
        ]);
        $u->forceFill(['provider_plan_active' => $plan, 'provider_plan_activated_at' => $plan ? now() : null, 'locale' => $locale ?? 'en'])->save();

        return $u->fresh();
    }

    private function mentor(bool $plan = true, ?string $locale = null): MentorProfile
    {
        $u = $this->user('mentor', $plan, $locale);

        return MentorProfile::create([
            'user_id' => $u->id, 'slug' => 'm-'.$u->id, 'profession' => 'Tutor',
            'verification_status' => 'approved', 'is_listed' => true, 'timezone' => 'Asia/Jerusalem',
            'chat_price_cents' => 1000, 'zoom_price_cents' => 2000,
        ]);
    }

    private function mkSession_provider(): MentorProfile
    {
        return $this->mentor();
    }

    private function mkSession(MentorProfile $p, User $student, string $status = 'upcoming', ?string $url = self::LINK, string $at = '2026-11-20 10:00:00'): MentorSession
    {
        return MentorSession::create([
            'mentor_profile_id' => $p->id, 'mentor_id' => $p->user_id, 'student_id' => $student->id,
            'type' => 'zoom', 'status' => $status, 'scheduled_at' => $at,
            'price_cents' => 2000, 'payment_status' => 'unpaid', 'timezone' => 'UTC', 'meeting_url' => $url,
        ]);
    }

    private function share(User $as, MentorSession $s, array $body = [])
    {
        return $this->actingAs($as)->postJson("/api/v1/sessions/{$s->id}/share-link", $body);
    }

    public function test_guests_are_rejected(): void
    {
        $this->postJson('/api/v1/sessions/1/share-link', [])->assertUnauthorized();
    }

    public function test_the_provider_shares_the_existing_link_and_the_student_can_read_it(): void
    {
        Queue::fake();
        $p = $this->mentor();
        $student = $this->user();
        $s = $this->mkSession($p, $student);

        $res = $this->share($p->user, $s)->assertCreated();
        $convId = $res->json('data.conversation_id');
        $this->assertSame($p->user_id, $res->json('data.message.sender_id'));
        $this->assertStringContainsString(self::LINK, $res->json('data.message.body'));
        $this->assertSame(self::LINK, $res->json('data.session.meeting_url'));

        $this->assertSame(1, ConversationMessage::count());
        $conversation = Conversation::findOrFail($convId);
        $this->assertSame($student->id, $conversation->student_id);
        $this->assertSame($p->user_id, $conversation->mentor_id);

        // the student receives it, in the same thread the provider wrote to
        $thread = $this->actingAs($student)->getJson("/api/v1/conversations/{$convId}")->assertOk();
        $this->assertStringContainsString(self::LINK, collect($thread->json('data.messages'))->last()['body']);
        // an outsider cannot read it
        $this->actingAs($this->user())->getJson("/api/v1/conversations/{$convId}")->assertForbidden();
    }

    public function test_a_pasted_link_becomes_the_session_link_and_is_sent(): void
    {
        Queue::fake();
        $p = $this->mentor();
        $s = $this->mkSession($p, $this->user(), 'upcoming', null);

        $meet = 'https://meet.google.com/abc-defg-hij';
        $this->share($p->user, $s, ['meeting_url' => $meet])->assertCreated();

        $this->assertSame($meet, $s->fresh()->meeting_url);
        $this->assertStringContainsString($meet, ConversationMessage::first()->body);
        Queue::assertPushed(SyncSessionToCalendarJob::class);
    }

    public function test_the_text_follows_the_providers_language(): void
    {
        Queue::fake();
        $p = $this->mentor(true, 'ar');
        $s = $this->mkSession($p, $this->user());

        $body = $this->share($p->user, $s)->assertCreated()->json('data.message.body');
        $this->assertStringContainsString('رابط الاجتماع', $body);
        $this->assertStringContainsString('2026-11-20 10:00', $body);
        $this->assertStringContainsString(self::LINK, $body);
    }

    public function test_only_the_sessions_provider_may_share(): void
    {
        Queue::fake();
        $p = $this->mentor();
        $student = $this->user();
        $s = $this->mkSession($p, $student);

        $this->share($student, $s)->assertForbidden();                      // the student
        $this->share($this->mentor()->user, $s)->assertForbidden();         // another provider
        $this->share($this->user(), $s)->assertForbidden();                  // an outsider
        $this->share($this->user('admin'), $s)->assertForbidden();           // not even an admin
        $this->assertSame(0, ConversationMessage::count());
    }

    public function test_a_provider_without_an_active_plan_cannot_share(): void
    {
        Queue::fake();
        $p = $this->mentor(false);
        $s = $this->mkSession($p, $this->user());

        $this->share($p->user, $s)->assertForbidden();
        $this->assertSame(0, ConversationMessage::count());
    }

    public function test_only_accepted_upcoming_sessions_can_be_shared(): void
    {
        Queue::fake();
        $p = $this->mentor();
        foreach (['pending', 'completed', 'cancelled', 'declined'] as $i => $status) {
            $s = $this->mkSession($p, $this->user(), $status, self::LINK, '2026-11-2'.$i.' 10:00:00');
            $this->share($p->user, $s)->assertUnprocessable()->assertJsonValidationErrors('session');
        }
        $this->assertSame(0, ConversationMessage::count());
    }

    public function test_without_a_real_link_nothing_is_shared(): void
    {
        Queue::fake();
        $p = $this->mkSession_provider();
        $student = $this->user();

        // no link at all
        $this->share($p->user, $this->mkSession($p, $student, 'upcoming', null))
            ->assertUnprocessable()->assertJsonValidationErrors('meeting_url');

        // a session accepted without a link stays link-less: nothing is made up, nothing is posted
        $s = $this->mkSession($p, $student, 'pending', null, '2026-11-21 10:00:00');
        $this->actingAs($p->user)->postJson("/api/v1/sessions/{$s->id}", ['action' => 'accept'])
            ->assertOk()->assertJsonPath('data.status', 'upcoming')->assertJsonPath('data.meeting_url', null);
        $this->assertNull($s->fresh()->meeting_url);
        $this->share($p->user, $s->fresh())->assertUnprocessable()->assertJsonValidationErrors('meeting_url');
        $this->assertSame(0, ConversationMessage::count());
    }

    public function test_accepting_with_a_real_https_link_stores_it_and_other_links_are_refused(): void
    {
        Queue::fake();
        $p = $this->mkSession_provider();
        $student = $this->user();

        $ok = $this->mkSession($p, $student, 'pending', null, '2026-11-22 10:00:00');
        $this->actingAs($p->user)->postJson("/api/v1/sessions/{$ok->id}", ['action' => 'accept', 'meeting_url' => self::LINK])
            ->assertOk()->assertJsonPath('data.meeting_url', self::LINK);

        foreach (['http://zoom.us/j/1', 'javascript:alert(1)', 'ftp://x.test/a'] as $i => $bad) {
            $s = $this->mkSession($p, $student, 'pending', null, '2026-11-2'.(3 + $i).' 10:00:00');
            $this->actingAs($p->user)->postJson("/api/v1/sessions/{$s->id}", ['action' => 'accept', 'meeting_url' => $bad])
                ->assertUnprocessable();
            $this->assertSame('pending', $s->fresh()->status);
        }
        $this->assertSame(0, ConversationMessage::count());
    }

    public function test_an_old_placeholder_link_reads_as_no_link_and_is_never_shared(): void
    {
        Queue::fake();
        $p = $this->mkSession_provider();
        $student = $this->user();
        $legacy = 'https://meet.google.com/lookup/talimi-99';
        $s = $this->mkSession($p, $student, 'upcoming', $legacy);

        // stored untouched, but the API (both sides) shows no link
        $this->assertSame($legacy, DB::table('mentor_sessions')->where('id', $s->id)->value('meeting_url'));
        $this->actingAs($p->user)->getJson("/api/v1/sessions/{$s->id}")->assertOk()->assertJsonPath('data.meeting_url', null);
        $this->actingAs($student)->getJson("/api/v1/sessions/{$s->id}")->assertOk()->assertJsonPath('data.meeting_url', null);
        $this->share($p->user, $s)->assertUnprocessable()->assertJsonValidationErrors('meeting_url');

        // the provider can still supply a real link afterwards (existing sharing flow)
        $this->share($p->user, $s, ['meeting_url' => self::LINK])->assertCreated()
            ->assertJsonPath('data.session.meeting_url', self::LINK);
        $this->assertSame(self::LINK, $s->fresh()->meeting_url);
    }

    public function test_only_https_links_are_accepted(): void
    {
        Queue::fake();
        $p = $this->mentor();
        $s = $this->mkSession($p, $this->user(), 'upcoming', null);

        foreach (['http://zoom.us/j/1', 'javascript:alert(1)', 'ftp://x.test/a', 'not a link', 'zoom.us/j/1', 'https://'] as $bad) {
            $this->share($p->user, $s, ['meeting_url' => $bad])->assertUnprocessable();
        }
        $this->assertNull($s->fresh()->meeting_url);
        $this->assertSame(0, ConversationMessage::count());
    }

    public function test_the_conversation_is_created_when_it_does_not_exist_yet(): void
    {
        Queue::fake();
        $p = $this->mentor();
        $student = $this->user();
        $s = $this->mkSession($p, $student);
        $this->assertSame(0, Conversation::count());

        $this->share($p->user, $s)->assertCreated();

        $this->assertSame(1, Conversation::where('student_id', $student->id)->where('mentor_id', $p->user_id)->count());
    }
}
