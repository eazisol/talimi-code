<?php

namespace Tests\Feature;

use App\Models\SupportReport;
use App\Models\User;
use App\Services\AiService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SupportReportTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(string $role = 'student'): User
    {
        return User::create(['name' => 'Test', 'email' => $role.'@example.com', 'password' => 'password', 'role' => $role]);
    }

    public function test_a_user_can_file_a_report_with_a_screenshot_and_admins_can_review_it(): void
    {
        Storage::fake('private');
        $student = $this->makeUser();

        $this->actingAs($student)->post('/api/v1/support/reports', [
            'description' => 'The summary page shows a blank editor after saving.',
            'page' => '/summaries/12',
            'screenshot' => UploadedFile::fake()->image('shot.png'),
        ], ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('report.status', 'open');

        $report = SupportReport::first();
        $this->assertNotNull($report->screenshot_path);
        Storage::disk('private')->assertExists($report->screenshot_path);

        $this->actingAs($student)->getJson('/api/v1/admin/support-reports')->assertForbidden();

        $admin = $this->makeUser('admin');
        $this->actingAs($admin)->getJson('/api/v1/admin/support-reports')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.has_screenshot', true)
            ->assertJsonPath('data.0.page', '/summaries/12')
            ->assertJsonPath('stats.open', 1);

        $this->actingAs($admin)->get("/api/v1/admin/support-reports/{$report->id}/screenshot")->assertOk();

        $this->actingAs($admin)->putJson("/api/v1/admin/support-reports/{$report->id}", ['status' => 'resolved', 'admin_note' => 'Fixed in 1.2'])
            ->assertOk()
            ->assertJsonPath('report.status', 'resolved');

        $this->actingAs($admin)->getJson('/api/v1/admin/support-reports?status=open')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_short_descriptions_are_rejected(): void
    {
        $this->actingAs($this->makeUser())->postJson('/api/v1/support/reports', ['description' => 'bad'])->assertStatus(422);
    }

    public function test_assistant_chat_answers_from_the_product_guide(): void
    {
        $student = $this->makeUser();

        // Earlier turns come from the saved conversation, not from the client.
        $this->mock(AiService::class, function ($mock) {
            $mock->shouldReceive('answerQuestion')->once()->andReturn('Hello!');
            $mock->shouldReceive('answerQuestion')
                ->once()
                ->withArgs(function (string $context, string $question) {
                    return str_contains($context, 'Talimi Assistant')
                        && str_contains($context, 'Student: hi')
                        && str_contains($context, 'Assistant: Hello!')
                        && str_contains($context, '/summaries')
                        && $question === 'How do I set a weekly goal?';
                })
                ->andReturn('Click the goal badge on the dashboard.');
        });

        $conversationId = $this->actingAs($student)
            ->postJson('/api/v1/assistant/chat', ['message' => 'hi'])
            ->assertOk()
            ->json('conversation_id');

        $this->actingAs($student)->postJson('/api/v1/assistant/chat', [
            'message' => 'How do I set a weekly goal?',
            'conversation_id' => $conversationId,
            'page' => '/summaries',
        ])->assertOk()->assertJsonPath('answer', 'Click the goal badge on the dashboard.');
    }
}
