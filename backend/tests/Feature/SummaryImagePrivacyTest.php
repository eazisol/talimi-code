<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Lecture;
use App\Models\Summary;
use App\Models\User;
use App\Services\PdfService;
use App\Support\SummaryHtmlGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Image and link safety of summary rich text: only images Talimi stored itself (or a small inline
 * PNG/JPEG/GIF) survive, SVG never does, external addresses are removed (tracking + SSRF in the PDF),
 * data: links are dropped, and images are cleaned up with their summary.
 */
class SummaryImagePrivacyTest extends TestCase
{
    use RefreshDatabase;

    private function summaryFor(User $user): Summary
    {
        $course = Course::create(['user_id' => $user->id, 'name' => 'Privacy course']);
        $lecture = Lecture::create([
            'user_id' => $user->id, 'course_id' => $course->id, 'title' => 'Privacy lecture', 'lecture_no' => 1,
            'language' => 'en', 'audio_path' => 'a.mp3', 'audio_mime' => 'audio/mpeg', 'audio_size' => 10,
        ]);

        return Summary::create([
            'lecture_id' => $lecture->id, 'title' => 'Privacy', 'content_markdown' => '# x', 'language' => 'en', 'model' => 'test',
        ]);
    }

    private function user(string $email = 'priv@example.com'): User
    {
        return User::create(['name' => 'Priv', 'email' => $email, 'password' => 'password']);
    }

    private function saved(Summary $summary, User $user, string $html): string
    {
        $this->actingAs($user)->putJson("/api/v1/summaries/{$summary->id}", ['content_html' => $html])->assertOk();

        return (string) $summary->fresh()->content_html;
    }

    public function test_external_image_addresses_are_removed(): void
    {
        $user = $this->user();
        $summary = $this->summaryFor($user);

        $stored = $this->saved($summary, $user, '<p>Hi <img src="https://tracker.example/pixel.gif" alt="x"> there</p>'
            .'<p><img src="http://169.254.169.254/latest/meta-data" alt="metadata"></p>'
            .'<p><img src="//evil.example/a.png"></p>');

        $this->assertStringNotContainsString('<img', $stored);
        $this->assertStringNotContainsString('tracker.example', $stored);
        $this->assertStringNotContainsString('169.254', $stored);
        $this->assertStringContainsString('Hi', $stored);
    }

    public function test_svg_and_non_image_data_uris_are_removed_but_small_raster_data_images_stay(): void
    {
        $user = $this->user('svg@example.com');
        $summary = $this->summaryFor($user);
        $png = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';

        $stored = $this->saved($summary, $user,
            '<p><img src="data:image/svg+xml;base64,PHN2ZyBvbmxvYWQ9ImFsZXJ0KDEpIi8+"></p>'
            .'<p><img src="data:text/html;base64,PHNjcmlwdD5hbGVydCgxKTwvc2NyaXB0Pg=="></p>'
            .'<p><img src="'.$png.'" alt="dot"></p>');

        $this->assertStringNotContainsString('svg', $stored);
        $this->assertStringNotContainsString('text/html', $stored);
        $this->assertStringContainsString($png, $stored);
    }

    public function test_images_stored_by_talimi_survive_and_a_data_link_does_not(): void
    {
        Storage::fake('public');
        Storage::fake('local');
        $user = $this->user('own@example.com');
        $summary = $this->summaryFor($user);

        $upload = $this->actingAs($user)->postJson("/api/v1/summaries/{$summary->id}/images", [
            'image' => UploadedFile::fake()->image('chart.png', 20, 20),
        ])->assertCreated();
        $url = $upload->json('url');

        $stored = $this->saved($summary, $user,
            '<p><img src="'.$url.'" alt="chart"></p><p><a href="data:text/html;base64,PHNjcmlwdD4=">bad</a> <a href="https://example.com/ok">ok</a></p>');

        // stored in ONE canonical spelling (no signature, no host): the API signs it when it hands the HTML out
        $this->assertMatchesRegularExpression('#<img src="/api/v1/summary-images/'.$summary->id.'/[0-9a-f-]+\.png"#', $stored);
        $this->assertStringNotContainsString('signature=', $stored);
        $this->assertStringNotContainsString('data:text/html', $stored);
        $this->assertStringContainsString('https://example.com/ok', $stored);
    }

    public function test_a_path_outside_the_summary_image_folder_is_rejected(): void
    {
        $this->assertSame('', SummaryHtmlGuard::restrict('<img src="'.Storage::disk('public')->url('avatars/me.png').'">'));
        $this->assertSame('', SummaryHtmlGuard::restrict('<img src="'.Storage::disk('public')->url('summary-images/1/../../.env').'">'));
        $this->assertSame('', SummaryHtmlGuard::restrict('<img src="'.Storage::disk('public')->url('summary-images/1/a.svg').'">'));
    }

    public function test_pdf_renders_stored_images_from_disk_and_never_requests_a_remote_url(): void
    {
        Storage::fake('public');
        Storage::fake('local');
        $user = $this->user('pdf@example.com');
        $summary = $this->summaryFor($user);
        $url = $this->actingAs($user)->postJson("/api/v1/summaries/{$summary->id}/images", [
            'image' => UploadedFile::fake()->image('p.png', 30, 30),
        ])->assertCreated()->json('url');
        $this->saved($summary, $user, '<p><img src="'.$url.'" alt="p"></p>');

        $data = app(PdfService::class)->summaryViewData($summary->fresh());
        $this->assertStringNotContainsString('http', (string) preg_replace('/alt="[^"]*"/', '', $data['contentHtml']));
        $this->assertStringContainsString('summary-images', $data['contentHtml']);

        // Rows saved before the guard existed are also cleaned at render time.
        $summary->forceFill(['content_html' => '<p><img src="https://evil.example/x.png"></p>'])->saveQuietly();
        \Illuminate\Support\Facades\DB::table('summaries')->where('id', $summary->id)
            ->update(['content_html' => '<p>Old <img src="https://evil.example/x.png"></p>']);
        $old = app(PdfService::class)->summaryViewData($summary->fresh());
        $this->assertStringNotContainsString('evil.example', $old['contentHtml']);

        $this->actingAs($user)->get("/api/v1/summaries/{$summary->id}/pdf")->assertOk();
    }

    public function test_pdf_contains_an_inline_chart_image_and_a_stored_image(): void
    {
        Storage::fake('public');
        Storage::fake('local');
        $user = $this->user('chart@example.com');
        $summary = $this->summaryFor($user);
        $url = $this->actingAs($user)->postJson("/api/v1/summaries/{$summary->id}/images", [
            'image' => UploadedFile::fake()->image('stored.png', 40, 40),
        ])->assertCreated()->json('url');
        // what the editor inserts for a graph: a small PNG data URI (a real 1x1 PNG)
        $png = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';
        $this->saved($summary, $user, '<p>Chart</p><p><img src="'.$png.'" alt="graph"></p><p><img src="'.$url.'" alt="stored"></p>');

        $pdf = $this->actingAs($user)->get("/api/v1/summaries/{$summary->id}/pdf", ['Accept' => 'application/pdf']);
        $pdf->assertOk();
        $bytes = $pdf->streamedContent();
        $this->assertStringStartsWith('%PDF', $bytes);
        // two images made it into the document (dompdf writes one /Subtype /Image object each)
        $this->assertGreaterThanOrEqual(2, substr_count($bytes, '/Subtype /Image'));
    }

    public function test_deleting_a_summary_removes_its_images(): void
    {
        Storage::fake('public');
        Storage::fake('local');
        $user = $this->user('del@example.com');
        $summary = $this->summaryFor($user);
        $this->actingAs($user)->postJson("/api/v1/summaries/{$summary->id}/images", [
            'image' => UploadedFile::fake()->image('d.png', 10, 10),
        ])->assertCreated();
        $this->assertNotEmpty(Storage::disk('local')->files("summary-images/{$summary->id}"));
        $this->assertEmpty(Storage::disk('public')->files("summary-images/{$summary->id}"), 'never on the public disk');

        $this->actingAs($user)->deleteJson("/api/v1/summaries/{$summary->id}")->assertOk();

        $this->assertEmpty(Storage::disk('local')->files("summary-images/{$summary->id}"));
    }

    public function test_another_student_cannot_upload_into_my_summary_and_svg_uploads_are_refused(): void
    {
        Storage::fake('public');
        Storage::fake('local');
        $owner = $this->user('o1@example.com');
        $other = $this->user('o2@example.com');
        $summary = $this->summaryFor($owner);

        $this->actingAs($other)->postJson("/api/v1/summaries/{$summary->id}/images", [
            'image' => UploadedFile::fake()->image('x.png', 5, 5),
        ])->assertNotFound();

        $svg = UploadedFile::fake()->createWithContent('x.svg', '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"/>');
        $this->actingAs($owner)->postJson("/api/v1/summaries/{$summary->id}/images", ['image' => $svg])->assertStatus(422);

        // A real file on disk named .png whose bytes are SVG: the type is read from the content, not the name.
        $tmp = tempnam(sys_get_temp_dir(), 'svg');
        file_put_contents($tmp, '<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"/>');
        $disguised = new UploadedFile($tmp, 'x.png', null, null, true);
        $this->actingAs($owner)->postJson("/api/v1/summaries/{$summary->id}/images", ['image' => $disguised])->assertStatus(422);
    }
}
