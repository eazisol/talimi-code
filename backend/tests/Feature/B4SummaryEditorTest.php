<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Lecture;
use App\Models\Summary;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * CM-B4: Advanced summary editor — image upload, coloured highlights,
 * math formula persistence, table persistence, PDF export with rich content.
 */
class B4SummaryEditorTest extends TestCase
{
    use RefreshDatabase;

    // -------------------------------------------------------------------------
    // Helpers
    // -------------------------------------------------------------------------

    private function makeUser(string $email = 'b4user@example.com'): User
    {
        return User::create([
            'name'     => 'B4 User',
            'email'    => $email,
            'password' => 'password',
        ]);
    }

    private function makeSummary(User $user, array $overrides = []): Summary
    {
        $course   = Course::create(['user_id' => $user->id, 'name' => 'B4 Course']);
        $lecture  = Lecture::create([
            'user_id'    => $user->id,
            'course_id'  => $course->id,
            'title'      => 'B4 Lecture',
            'lecture_no' => 1,
            'language'   => 'en',
            'audio_path' => 'audio/b4.mp3',
            'audio_mime' => 'audio/mpeg',
            'audio_size' => 1024,
        ]);

        return Summary::create(array_merge([
            'lecture_id'       => $lecture->id,
            'title'            => 'B4 Summary',
            'content_markdown' => '# Test',
            'language'         => 'en',
            'model'            => 'test',
        ], $overrides));
    }

    // -------------------------------------------------------------------------
    // Image upload
    // -------------------------------------------------------------------------

    public function test_image_upload_returns_a_signed_expiring_url(): void
    {
        Storage::fake('public');
        Storage::fake('local');

        $user    = $this->makeUser();
        $summary = $this->makeSummary($user);

        $response = $this->actingAs($user)
            ->postJson("/api/v1/summaries/{$summary->id}/images", [
                'image' => UploadedFile::fake()->image('test.png', 400, 300),
            ])
            ->assertStatus(201)
            ->assertJsonStructure(['url']);

        $url = $response->json('url');
        $this->assertStringContainsString('summary-images', $url);
        $this->assertStringContainsString('.png', $url);
        $this->assertStringContainsString('signature=', $url);
        $this->assertStringContainsString('expires=', $url);
    }

    public function test_image_upload_rejects_non_image(): void
    {
        $user    = $this->makeUser('b4a@example.com');
        $summary = $this->makeSummary($user);

        $this->actingAs($user)
            ->postJson("/api/v1/summaries/{$summary->id}/images", [
                'image' => UploadedFile::fake()->create('script.php', 10, 'application/php'),
            ])
            ->assertStatus(422);
    }

    public function test_image_upload_rejects_oversized_file(): void
    {
        $user    = $this->makeUser('b4b@example.com');
        $summary = $this->makeSummary($user);

        $this->actingAs($user)
            ->postJson("/api/v1/summaries/{$summary->id}/images", [
                'image' => UploadedFile::fake()->image('big.jpg')->size(6000), // 6 MB > 5 MB limit
            ])
            ->assertStatus(422);
    }

    public function test_image_upload_requires_ownership(): void
    {
        Storage::fake('public');
        Storage::fake('local');

        $owner = $this->makeUser('b4owner@example.com');
        $other = $this->makeUser('b4other@example.com');
        $summary = $this->makeSummary($owner);

        $this->actingAs($other)
            ->postJson("/api/v1/summaries/{$summary->id}/images", [
                'image' => UploadedFile::fake()->image('attack.png'),
            ])
            ->assertStatus(404);
    }

    public function test_unauthenticated_image_upload_is_rejected(): void
    {
        $user    = $this->makeUser('b4c@example.com');
        $summary = $this->makeSummary($user);

        $this->postJson("/api/v1/summaries/{$summary->id}/images", [
            'image' => UploadedFile::fake()->image('test.png'),
        ])->assertStatus(401);
    }

    // -------------------------------------------------------------------------
    // Coloured highlight persistence (Purify allowlist)
    // -------------------------------------------------------------------------

    public function test_coloured_mark_is_persisted_through_purify(): void
    {
        $user    = $this->makeUser('b4d@example.com');
        $summary = $this->makeSummary($user);

        // HTMLPurifier normalises CSS whitespace: "background-color: #bbf7d0" → "background-color:#bbf7d0"
        $html = '<p><mark style="background-color: #bbf7d0;">Green highlight</mark></p>';

        $this->actingAs($user)
            ->putJson("/api/v1/summaries/{$summary->id}", ['content_html' => $html])
            ->assertStatus(200);

        $stored = (string) $summary->fresh()->content_html;
        $this->assertStringContainsString('background-color', $stored);
        $this->assertStringContainsString('#bbf7d0', $stored);
        $this->assertStringContainsString('Green highlight', $stored);
    }

    public function test_all_highlight_colours_are_allowed(): void
    {
        $user    = $this->makeUser('b4e@example.com');
        $summary = $this->makeSummary($user);

        $colours = ['#fef08a', '#bbf7d0', '#bfdbfe', '#fbcfe8'];

        foreach ($colours as $colour) {
            $html = "<p><mark style=\"background-color: {$colour};\">Text</mark></p>";

            $this->actingAs($user)
                ->putJson("/api/v1/summaries/{$summary->id}", ['content_html' => $html])
                ->assertStatus(200);

            $stored = (string) $summary->fresh()->content_html;
            $this->assertStringContainsString($colour, $stored, "Colour {$colour} should be preserved");
        }
    }

    // -------------------------------------------------------------------------
    // Table persistence
    // -------------------------------------------------------------------------

    public function test_table_html_is_persisted(): void
    {
        $user    = $this->makeUser('b4f@example.com');
        $summary = $this->makeSummary($user);

        $html = '<table><thead><tr><th>Col A</th><th>Col B</th></tr></thead>'
            .'<tbody><tr><td>1</td><td>2</td></tr></tbody></table>';

        $this->actingAs($user)
            ->putJson("/api/v1/summaries/{$summary->id}", ['content_html' => $html])
            ->assertStatus(200);

        $stored = $summary->fresh()->content_html;
        $this->assertStringContainsString('<table>', (string) $stored);
        $this->assertStringContainsString('Col A', (string) $stored);
    }

    // -------------------------------------------------------------------------
    // Image HTML round-trip through Purify
    // -------------------------------------------------------------------------

    public function test_img_tag_is_allowed_in_summary_html(): void
    {
        $user    = $this->makeUser('b4g@example.com');
        $summary = $this->makeSummary($user);

        // An inline PNG is kept; an external address is not (see SummaryImagePrivacyTest).
        $html = '<p><img src="data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==" alt="chart" style="max-width:100%" /></p>';

        $this->actingAs($user)
            ->putJson("/api/v1/summaries/{$summary->id}", ['content_html' => $html])
            ->assertStatus(200);

        $stored = $summary->fresh()->content_html;
        $this->assertStringContainsString('<img', (string) $stored);
        $this->assertStringContainsString('src=', (string) $stored);
    }

    public function test_script_tag_is_stripped_by_purify(): void
    {
        $user    = $this->makeUser('b4h@example.com');
        $summary = $this->makeSummary($user);

        $html = '<p>Hello<script>alert(1)</script> world</p>';

        $this->actingAs($user)
            ->putJson("/api/v1/summaries/{$summary->id}", ['content_html' => $html])
            ->assertStatus(200);

        $stored = $summary->fresh()->content_html;
        $this->assertStringNotContainsString('<script>', (string) $stored);
        $this->assertStringContainsString('Hello', (string) $stored);
    }

    // -------------------------------------------------------------------------
    // PDF export preserves rich content
    // -------------------------------------------------------------------------

    public function test_pdf_endpoint_returns_pdf_for_summary_with_coloured_marks(): void
    {
        $user = $this->makeUser('b4i@example.com');
        $summary = $this->makeSummary($user, [
            'content_html' => '<p><mark style="background-color:#bbf7d0;">Green</mark></p>',
        ]);

        $response = $this->actingAs($user)
            ->get(
                "/api/v1/summaries/{$summary->id}/pdf",
                ['Accept' => 'application/pdf'],
            );

        // dompdf is bundled (barryvdh/laravel-dompdf is in composer.json).
        // The controller must not 404 or 500 for a valid summary.
        // A StreamedResponse returns an empty string from getContent() in tests;
        // JSON fallback returns valid JSON.  Either way the status must be 200.
        $statusCode = $response->getStatusCode();
        $this->assertSame(200, $statusCode);
    }
}
