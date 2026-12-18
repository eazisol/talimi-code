<?php

namespace Tests\Feature;

use App\Events\AppNotificationCreated;
use App\Events\ConversationMessageSent;
use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Models\MentorProfile;
use App\Models\User;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Batch 11: Reverb configuration contract and broadcast event shape. Channel authorization itself
 * is covered through the HTTP endpoint in B7RealtimeChannelAuthTest; this adds the config names the
 * deploy scripts / frontend rely on, the event contract and direct channel-callback denials.
 * No network, no Reverb process.
 */
class B11ReverbConfigTest extends TestCase
{
    use RefreshDatabase;

    private function user(string $role): User
    {
        return User::create([
            'name' => ucfirst($role), 'email' => uniqid($role).'@example.com', 'password' => 'password', 'role' => $role,
        ]);
    }

    public function test_reverb_config_reads_the_documented_env_names(): void
    {
        $source = file_get_contents(config_path('reverb.php')).file_get_contents(config_path('broadcasting.php'));

        foreach (['REVERB_APP_ID', 'REVERB_APP_KEY', 'REVERB_APP_SECRET', 'REVERB_HOST', 'REVERB_PORT', 'REVERB_SCHEME',
            'REVERB_ALLOWED_ORIGINS', 'REVERB_SERVER_HOST', 'REVERB_SERVER_PORT', 'BROADCAST_CONNECTION'] as $name) {
            $this->assertStringContainsString("'{$name}'", $source, "{$name} is not read by config/");
        }
    }

    public function test_env_example_documents_every_reverb_variable(): void
    {
        $example = file_get_contents(base_path('.env.example'));

        foreach (['BROADCAST_CONNECTION=reverb', 'REVERB_APP_ID=', 'REVERB_APP_KEY=', 'REVERB_APP_SECRET=', 'REVERB_HOST=',
            'REVERB_PORT=', 'REVERB_SERVER_PORT=', 'REVERB_SCHEME=', 'REVERB_ALLOWED_ORIGINS='] as $line) {
            $this->assertStringContainsString($line, $example);
        }
        // Placeholders only: no committed key material.
        $this->assertMatchesRegularExpression('/^REVERB_APP_SECRET=\s*$/m', $example);
    }

    public function test_no_env_calls_outside_config_so_config_cache_is_safe(): void
    {
        foreach (['app', 'routes'] as $dir) {
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(base_path($dir)));
            foreach ($iterator as $file) {
                if ($file->isFile() && $file->getExtension() === 'php') {
                    $this->assertDoesNotMatchRegularExpression(
                        '/[^\w>:]env\(/',
                        file_get_contents($file->getPathname()),
                        $file->getPathname().' calls env() outside config/',
                    );
                }
            }
        }
    }

    public function test_events_broadcast_synchronously_so_no_queue_worker_is_needed(): void
    {
        $this->assertTrue(is_subclass_of(ConversationMessageSent::class, ShouldBroadcastNow::class));
        $this->assertTrue(is_subclass_of(AppNotificationCreated::class, ShouldBroadcastNow::class));
        $this->assertFalse(is_subclass_of(ConversationMessageSent::class, ShouldQueue::class));
    }

    public function test_message_event_name_channel_and_payload_are_safe(): void
    {
        $student = $this->user('student');
        $mentor = $this->user('mentor');
        $profile = MentorProfile::create([
            'user_id' => $mentor->id, 'slug' => 'm-'.uniqid(), 'profession' => 'Tutor', 'verification_status' => 'approved',
        ]);
        $conversation = Conversation::create([
            'student_id' => $student->id, 'mentor_id' => $mentor->id, 'mentor_profile_id' => $profile->id,
        ]);
        $message = ConversationMessage::create(['conversation_id' => $conversation->id, 'sender_id' => $student->id, 'body' => 'hello']);

        $event = new ConversationMessageSent($message);

        $this->assertSame('message.sent', $event->broadcastAs());
        $channels = $event->broadcastOn();
        $this->assertInstanceOf(PrivateChannel::class, $channels[0]);
        $this->assertSame("private-conversation.{$conversation->id}", $channels[0]->name);

        $payload = $event->broadcastWith()['message'];
        $this->assertEqualsCanonicalizing(
            ['id', 'conversation_id', 'sender_id', 'sender_name', 'body', 'read_at', 'meeting', 'created_at'],
            array_keys($payload),
        );
        $this->assertNull($payload['meeting'], 'a plain message carries no meeting card');
        $json = json_encode($payload);
        foreach (['email', 'password', 'token', 'remember'] as $leak) {
            $this->assertStringNotContainsString($leak, strtolower($json));
        }
    }

    public function test_channel_callbacks_deny_non_participants_directly(): void
    {
        $student = $this->user('student');
        $mentor = $this->user('mentor');
        $profile = MentorProfile::create([
            'user_id' => $mentor->id, 'slug' => 'm-'.uniqid(), 'profession' => 'Tutor', 'verification_status' => 'approved',
        ]);
        $conversation = Conversation::create([
            'student_id' => $student->id, 'mentor_id' => $mentor->id, 'mentor_profile_id' => $profile->id,
        ]);

        // The default test broadcaster is "null": load the real callbacks onto a log driver instead.
        config(['broadcasting.default' => 'log']);
        app(\Illuminate\Broadcasting\BroadcastManager::class)->purge('log');
        require base_path('routes/channels.php');
        $driver = app(\Illuminate\Broadcasting\BroadcastManager::class)->driver('log');
        $channels = $driver->getChannels()->all();

        $convo = $channels['conversation.{conversationId}'];
        $userCb = $channels['user.{userId}'];

        $this->assertTrue($convo($student, (string) $conversation->id));
        $this->assertTrue($convo($mentor, (string) $conversation->id));
        $this->assertFalse($convo($this->user('student'), (string) $conversation->id));
        $this->assertFalse($convo($this->user('admin'), (string) $conversation->id));
        $this->assertFalse($convo($student, 'abc'));
        $this->assertFalse($convo($student, '0'));
        $this->assertFalse($convo($student, '99999999'));

        $this->assertTrue($userCb($student, (string) $student->id));
        $this->assertFalse($userCb($student, (string) $mentor->id));
        $this->assertFalse($userCb($student, 'x1'));
    }
}
