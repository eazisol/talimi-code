<?php

namespace Tests\Feature;

use App\Models\Conversation;
use App\Models\MentorProfile;
use App\Models\User;
use Illuminate\Broadcasting\BroadcastManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * B7 item 6: authorization of the private realtime channels in routes/channels.php, exercised
 * through POST /api/v1/broadcasting/auth.
 *
 * PHPUnit's default broadcaster is "null", which authorizes nothing and signs nothing, so these
 * tests switch to the "reverb" driver with throw-away credentials. Authorizing a channel only
 * runs the callbacks and signs locally with HMAC; no Reverb server or network call is involved.
 */
class B7RealtimeChannelAuthTest extends TestCase
{
    use RefreshDatabase;

    private const SOCKET_ID = '1234.5678';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'broadcasting.default' => 'reverb',
            'broadcasting.connections.reverb.key' => 'test-reverb-key',
            'broadcasting.connections.reverb.secret' => 'test-reverb-secret',
            'broadcasting.connections.reverb.app_id' => 'test-app',
            'broadcasting.connections.reverb.options.host' => 'reverb.invalid',
            'broadcasting.connections.reverb.options.port' => 443,
            'broadcasting.connections.reverb.options.scheme' => 'https',
        ]);

        // Channels were registered on the "null" broadcaster during boot; register them on the
        // driver under test from the real routes file.
        app(BroadcastManager::class)->purge();
        require base_path('routes/channels.php');
    }

    private function user(string $role = 'student'): User
    {
        return User::create([
            'name' => ucfirst($role), 'email' => uniqid($role).'@example.com', 'password' => 'password', 'role' => $role,
        ]);
    }

    private function conversation(User $student, User $mentor): Conversation
    {
        $profile = MentorProfile::create([
            'user_id' => $mentor->id,
            'slug' => 'mentor-'.uniqid(),
            'profession' => 'Tutor',
            'verification_status' => 'approved',
        ]);

        return Conversation::create([
            'student_id' => $student->id, 'mentor_id' => $mentor->id, 'mentor_profile_id' => $profile->id,
        ]);
    }

    private function authorizeChannel(?User $user, string $channel)
    {
        $request = $user ? $this->actingAs($user) : $this;

        return $request->postJson('/api/v1/broadcasting/auth', [
            'socket_id' => self::SOCKET_ID,
            'channel_name' => $channel,
        ]);
    }

    // ---- conversation channel --------------------------------------------------------------

    public function test_the_student_and_the_mentor_can_subscribe_to_their_conversation(): void
    {
        $student = $this->user();
        $mentor = $this->user('mentor');
        $conversation = $this->conversation($student, $mentor);

        foreach ([$student, $mentor] as $participant) {
            $response = $this->authorizeChannel($participant, "private-conversation.{$conversation->id}");

            $response->assertOk()->assertJsonStructure(['auth']);
            $this->assertStringStartsWith('test-reverb-key:', $response->json('auth'));
        }
    }

    public function test_an_outsider_cannot_subscribe_to_a_conversation(): void
    {
        $conversation = $this->conversation($this->user(), $this->user('mentor'));

        $this->authorizeChannel($this->user(), "private-conversation.{$conversation->id}")->assertForbidden();
        $this->authorizeChannel($this->user('mentor'), "private-conversation.{$conversation->id}")->assertForbidden();
    }

    public function test_an_admin_cannot_subscribe_to_someone_elses_conversation(): void
    {
        $conversation = $this->conversation($this->user(), $this->user('mentor'));

        $this->authorizeChannel($this->user('admin'), "private-conversation.{$conversation->id}")->assertForbidden();
    }

    public function test_a_missing_conversation_is_forbidden(): void
    {
        $this->authorizeChannel($this->user(), 'private-conversation.999999')->assertForbidden();
    }

    // ---- user channel ------------------------------------------------------------------------

    public function test_a_user_can_subscribe_to_their_own_channel(): void
    {
        $user = $this->user();

        $this->authorizeChannel($user, "private-user.{$user->id}")
            ->assertOk()
            ->assertJsonStructure(['auth']);
    }

    public function test_a_user_cannot_subscribe_to_another_users_channel(): void
    {
        $user = $this->user();
        $other = $this->user();

        $this->authorizeChannel($user, "private-user.{$other->id}")->assertForbidden();
    }

    public function test_an_admin_cannot_subscribe_to_another_users_channel(): void
    {
        $admin = $this->user('admin');
        $user = $this->user();

        $this->authorizeChannel($admin, "private-user.{$user->id}")->assertForbidden();
        $this->authorizeChannel($admin, "private-user.{$admin->id}")->assertOk();
    }

    // ---- the endpoint itself -----------------------------------------------------------------

    public function test_unauthenticated_requests_are_rejected(): void
    {
        $user = $this->user();

        $this->authorizeChannel(null, "private-user.{$user->id}")->assertUnauthorized();
    }

    public function test_unknown_channels_are_forbidden(): void
    {
        $user = $this->user();

        $this->authorizeChannel($user, 'private-admin.broadcasts')->assertForbidden();
        $this->authorizeChannel($user, 'private-user.')->assertForbidden();
    }

    public function test_a_non_numeric_channel_id_is_never_authorized(): void
    {
        $user = $this->user();

        $this->authorizeChannel($user, 'private-user.abc')->assertForbidden();
        $this->authorizeChannel($user, 'private-conversation.abc')->assertForbidden();
    }
}
