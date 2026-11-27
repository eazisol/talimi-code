<?php

namespace Tests\Feature;

use App\Jobs\ProcessLectureJob;
use App\Models\Course;
use App\Models\Lecture;
use App\Models\Summary;
use App\Models\User;
use App\Services\AiService;
use App\Services\MarkdownService;
use App\Services\NotificationService;
use App\Services\PdfService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Stevebauman\Purify\Facades\Purify;
use Tests\TestCase;

class SummaryRichTextTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(string $email): User
    {
        return User::create([
            'name' => 'Test User',
            'email' => $email,
            'password' => 'password',
        ]);
    }

    private function makeLecture(User $user): Lecture
    {
        $course = Course::create(['user_id' => $user->id, 'name' => 'Anatomy']);

        return Lecture::create([
            'user_id' => $user->id,
            'course_id' => $course->id,
            'title' => 'Lecture 1',
            'lecture_no' => 1,
            'language' => 'en',
            'audio_path' => 'audio/one.mp3',
            'audio_mime' => 'audio/mpeg',
            'audio_size' => 1024,
        ]);
    }

    private function makeSummary(User $user, array $attributes = []): Summary
    {
        return Summary::create(array_merge([
            'lecture_id' => $this->makeLecture($user)->id,
            'title' => 'Lecture 1 Summary',
            'content_markdown' => '# Notes',
            'language' => 'en',
            'model' => 'gpt-test',
        ], $attributes));
    }

    public function test_it_persists_rich_text_html(): void
    {
        $user = $this->makeUser('owner@example.com');
        $summary = $this->makeSummary($user);

        $html = '<p><strong>Bold</strong> <em>italic</em> <u>underline</u> <mark>highlight</mark></p>';

        $this->actingAs($user)
            ->putJson("/api/v1/summaries/{$summary->id}", ['content_html' => $html])
            ->assertStatus(200)
            ->assertJsonPath('summary.content_html', $html);

        $this->assertSame($html, $summary->fresh()->content_html);
    }

    public function test_it_persists_title_and_markdown_alongside_html(): void
    {
        $user = $this->makeUser('owner@example.com');
        $summary = $this->makeSummary($user);

        $this->actingAs($user)
            ->putJson("/api/v1/summaries/{$summary->id}", [
                'title' => 'Updated title',
                'content_markdown' => '# Updated',
                'content_html' => '<h1>Updated</h1>',
            ])
            ->assertStatus(200)
            ->assertJsonPath('summary.title', 'Updated title')
            ->assertJsonPath('summary.content_markdown', '# Updated')
            ->assertJsonPath('summary.content_html', '<h1>Updated</h1>');

        $this->assertDatabaseHas('summaries', [
            'id' => $summary->id,
            'title' => 'Updated title',
            'content_markdown' => '# Updated',
            'content_html' => '<h1>Updated</h1>',
        ]);
    }

    public function test_it_leaves_untouched_fields_alone(): void
    {
        $user = $this->makeUser('owner@example.com');
        $summary = $this->makeSummary($user);

        $this->actingAs($user)
            ->putJson("/api/v1/summaries/{$summary->id}", ['content_html' => '<p>Only html</p>'])
            ->assertStatus(200)
            ->assertJsonPath('summary.title', 'Lecture 1 Summary')
            ->assertJsonPath('summary.content_markdown', '# Notes');
    }

    public function test_it_rejects_non_string_html(): void
    {
        $user = $this->makeUser('owner@example.com');
        $summary = $this->makeSummary($user);

        $this->actingAs($user)
            ->putJson("/api/v1/summaries/{$summary->id}", ['content_html' => ['not', 'a', 'string']])
            ->assertStatus(422)
            ->assertJsonValidationErrors('content_html');
    }

    public function test_another_user_cannot_update_the_summary(): void
    {
        $owner = $this->makeUser('owner@example.com');
        $intruder = $this->makeUser('intruder@example.com');
        $summary = $this->makeSummary($owner);

        $this->actingAs($intruder)
            ->putJson("/api/v1/summaries/{$summary->id}", ['content_html' => '<p>Mine now</p>'])
            ->assertStatus(404);

        $this->assertNull($summary->fresh()->content_html);
    }

    public function test_guests_cannot_update_the_summary(): void
    {
        $owner = $this->makeUser('owner@example.com');
        $summary = $this->makeSummary($owner);

        $this->putJson("/api/v1/summaries/{$summary->id}", ['content_html' => '<p>Mine now</p>'])
            ->assertStatus(401);
    }

    #[DataProvider('allowedMarkupProvider')]
    public function test_it_keeps_allowed_markup(string $html): void
    {
        $user = $this->makeUser('owner@example.com');
        $summary = $this->makeSummary($user);

        $this->actingAs($user)
            ->putJson("/api/v1/summaries/{$summary->id}", ['content_html' => $html])
            ->assertStatus(200)
            ->assertJsonPath('summary.content_html', $html);
    }

    public static function allowedMarkupProvider(): array
    {
        return [
            'paragraph' => ['<p>Text</p>'],
            'line break' => ['<p>One<br>Two</p>'],
            'headings' => ['<h1>One</h1><h2>Two</h2><h3>Three</h3><h4>Four</h4>'],
            'strong' => ['<p><strong>Bold</strong></p>'],
            'b' => ['<p><b>Bold</b></p>'],
            'em' => ['<p><em>Italic</em></p>'],
            'i' => ['<p><i>Italic</i></p>'],
            'u' => ['<p><u>Underline</u></p>'],
            'mark' => ['<p><mark>Highlight</mark></p>'],
            'unordered list' => ['<ul><li>One</li><li>Two</li></ul>'],
            'ordered list' => ['<ol><li>One</li><li>Two</li></ol>'],
            'blockquote' => ['<blockquote><p>Quote</p></blockquote>'],
            'code' => ['<p><code>$x = 1;</code></p>'],
            'pre' => ['<pre>$x = 1;</pre>'],
            'link' => ['<p><a href="https://example.com">Link</a></p>'],
        ];
    }

    public function test_it_normalizes_self_closing_breaks(): void
    {
        $user = $this->makeUser('owner@example.com');
        $summary = $this->makeSummary($user);

        $this->actingAs($user)
            ->putJson("/api/v1/summaries/{$summary->id}", ['content_html' => '<p>One<br />Two</p>'])
            ->assertStatus(200)
            ->assertJsonPath('summary.content_html', '<p>One<br>Two</p>');
    }

    public function test_markdown_tables_and_chemistry_notation_survive_sanitising(): void
    {
        $user = $this->makeUser('table@example.com');
        $summary = $this->makeSummary($user);

        $html = '<table><thead><tr><th>Term</th><th>Meaning</th></tr></thead><tbody><tr><td>Water</td><td>H<sub>2</sub>O and x<sup>2</sup></td></tr></tbody></table>';

        $this->actingAs($user)
            ->putJson("/api/v1/summaries/{$summary->id}", ['content_html' => $html])
            ->assertStatus(200);

        $stored = $summary->fresh()->content_html;
        $this->assertStringContainsString('<table>', $stored);
        $this->assertStringContainsString('<th>Term</th>', $stored);
        $this->assertStringContainsString('<sub>2</sub>', $stored);
        $this->assertStringContainsString('<sup>2</sup>', $stored);
    }

    public function test_a_generated_markdown_table_keeps_its_table_markup(): void
    {
        $markdown = "| Organelle | Role |
| --- | --- |
| Nucleus | DNA storage |
";
        $stored = Purify::config('summary')->clean(MarkdownService::toHtml($markdown));

        $this->assertStringContainsString('<table>', $stored);
        $this->assertStringContainsString('<td>Nucleus</td>', $stored);
    }

    public function test_tables_do_not_weaken_the_script_and_handler_stripping(): void
    {
        $user = $this->makeUser('tablexss@example.com');
        $summary = $this->makeSummary($user);

        $this->actingAs($user)->putJson("/api/v1/summaries/{$summary->id}", [
            'content_html' => '<table onclick="x()"><tr><td style="background:url(javascript:1)" onmouseover="y()">Cell<script>alert(1)</script></td></tr></table>',
        ])->assertStatus(200);

        $stored = $summary->fresh()->content_html;
        $this->assertStringContainsString('<td>Cell</td>', str_replace(['<table>', '</table>', '<tbody>', '</tbody>', '<tr>', '</tr>'], '', $stored));
        $this->assertStringNotContainsString('onclick', $stored);
        $this->assertStringNotContainsString('onmouseover', $stored);
        $this->assertStringNotContainsString('script', $stored);
        $this->assertStringNotContainsString('javascript', $stored);
    }

    public function test_it_strips_script_tags_and_their_contents(): void
    {
        $user = $this->makeUser('owner@example.com');
        $summary = $this->makeSummary($user);

        $this->actingAs($user)->putJson("/api/v1/summaries/{$summary->id}", [
            'content_html' => '<p>Safe</p><script>alert("xss")</script>',
        ])->assertStatus(200);

        $stored = $summary->fresh()->content_html;

        $this->assertStringNotContainsString('script', $stored);
        $this->assertStringNotContainsString('alert', $stored);
        $this->assertStringContainsString('<p>Safe</p>', $stored);
    }

    public function test_it_strips_style_tags_and_their_contents(): void
    {
        $user = $this->makeUser('owner@example.com');
        $summary = $this->makeSummary($user);

        $this->actingAs($user)->putJson("/api/v1/summaries/{$summary->id}", [
            'content_html' => '<style>body { display: none; }</style><p>Safe</p>',
        ])->assertStatus(200);

        $stored = $summary->fresh()->content_html;

        $this->assertStringNotContainsString('style', $stored);
        $this->assertStringNotContainsString('display', $stored);
        $this->assertStringContainsString('<p>Safe</p>', $stored);
    }

    public function test_it_strips_event_handler_attributes(): void
    {
        $user = $this->makeUser('owner@example.com');
        $summary = $this->makeSummary($user);

        $this->actingAs($user)->putJson("/api/v1/summaries/{$summary->id}", [
            'content_html' => '<p onclick="steal()" onmouseover="steal()">Safe</p>',
        ])->assertStatus(200);

        $stored = $summary->fresh()->content_html;

        $this->assertStringNotContainsString('onclick', $stored);
        $this->assertStringNotContainsString('onmouseover', $stored);
        $this->assertStringNotContainsString('steal', $stored);
        $this->assertStringContainsString('Safe', $stored);
    }

    #[DataProvider('unsafeHrefProvider')]
    public function test_it_strips_unsafe_link_hrefs(string $href): void
    {
        $user = $this->makeUser('owner@example.com');
        $summary = $this->makeSummary($user);

        $this->actingAs($user)->putJson("/api/v1/summaries/{$summary->id}", [
            'content_html' => '<p><a href="'.$href.'">Click</a></p>',
        ])->assertStatus(200);

        $stored = $summary->fresh()->content_html;

        $this->assertStringNotContainsString('href', $stored);
        $this->assertStringNotContainsString('alert', $stored);
        $this->assertStringContainsString('Click', $stored);
    }

    public static function unsafeHrefProvider(): array
    {
        return [
            'javascript' => ['javascript:alert(1)'],
            'mixed case javascript' => ['JaVaScRiPt:alert(1)'],
            'entity encoded javascript' => ['java&#115;cript:alert(1)'],
            'leading whitespace' => [' javascript:alert(1)'],
            'vbscript' => ['vbscript:alert(1)'],
            'data uri' => ['data:text/html;base64,PHNjcmlwdD5hbGVydCgxKTwvc2NyaXB0Pg=='],
        ];
    }

    public function test_it_keeps_safe_link_hrefs(): void
    {
        $user = $this->makeUser('owner@example.com');
        $summary = $this->makeSummary($user);

        $this->actingAs($user)->putJson("/api/v1/summaries/{$summary->id}", [
            'content_html' => '<p><a href="https://example.com" target="_blank">Link</a></p>',
        ])->assertStatus(200);

        $stored = $summary->fresh()->content_html;

        $this->assertStringContainsString('href="https://example.com"', $stored);
        $this->assertStringNotContainsString('target', $stored);
    }

    public function test_it_strips_headings_below_h4(): void
    {
        $user = $this->makeUser('owner@example.com');
        $summary = $this->makeSummary($user);

        $this->actingAs($user)->putJson("/api/v1/summaries/{$summary->id}", [
            'content_html' => '<h4>Kept</h4><h5>Five</h5><h6>Six</h6>',
        ])->assertStatus(200);

        $stored = $summary->fresh()->content_html;

        $this->assertStringContainsString('<h4>Kept</h4>', $stored);
        $this->assertStringNotContainsString('<h5', $stored);
        $this->assertStringNotContainsString('<h6', $stored);
        $this->assertStringContainsString('Five', $stored);
    }

    public function test_it_strips_inline_styles_and_disallowed_elements(): void
    {
        $user = $this->makeUser('owner@example.com');
        $summary = $this->makeSummary($user);

        $this->actingAs($user)->putJson("/api/v1/summaries/{$summary->id}", [
            'content_html' => '<p style="color:red;background-image:url(https://evil.test/x.png)">Red</p>'
                .'<img src="data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==" />'
                .'<iframe src="https://evil.test"></iframe>'
                .'<object data="https://evil.test/x.swf"></object>'
                .'<form action="https://evil.test"><input name="x">Cell</form>'
                .'<font color="red">Font</font>'
                .'<div><span>Nested</span></div>',
        ])->assertStatus(200);

        $stored = $summary->fresh()->content_html;

        // CM-B4: img is now ALLOWED (src/alt/width/height/style); only dangerous
        // attributes and elements are stripped.
        // Disallowed inline styles (color, background-image) are stripped.
        $this->assertStringNotContainsString('color:red', (string) $stored);
        $this->assertStringNotContainsString('url(', (string) $stored);
        // Dangerous elements that the allowlist never includes.
        $this->assertStringNotContainsString('<iframe', (string) $stored);
        $this->assertStringNotContainsString('<object', (string) $stored);
        $this->assertStringNotContainsString('<form', (string) $stored);
        $this->assertStringNotContainsString('<td', (string) $stored);
        $this->assertStringNotContainsString('<font', (string) $stored);
        $this->assertStringNotContainsString('evil.test', (string) $stored);
        // A small inline raster <img> is preserved; external image addresses are removed (SummaryImagePrivacyTest).
        $this->assertStringContainsString('<img', (string) $stored);
        $this->assertStringContainsString('data:image/png', (string) $stored);
        $this->assertStringContainsString('Red', (string) $stored);
        $this->assertStringContainsString('Cell', (string) $stored);
        $this->assertStringContainsString('Font', (string) $stored);
        // Bare div/span are part of the editor contract (see SPEC.md) and
        // survive without any attributes.
        $this->assertStringContainsString('<div><span>Nested</span></div>', (string) $stored);
    }

    public function test_it_keeps_editor_div_blocks_so_lines_do_not_merge(): void
    {
        $user = $this->makeUser('owner@example.com');
        $summary = $this->makeSummary($user);

        // contentEditable inserts a <div> per line on Enter; dropping the tag
        // would merge the lines into "Line oneLine two".
        $html = '<div>Line one</div><div>Line two</div>';

        $this->actingAs($user)
            ->putJson("/api/v1/summaries/{$summary->id}", ['content_html' => $html])
            ->assertStatus(200)
            ->assertJsonPath('summary.content_html', $html);
    }

    public function test_it_keeps_only_alignment_and_direction_styles(): void
    {
        $user = $this->makeUser('owner@example.com');
        $summary = $this->makeSummary($user);

        $this->actingAs($user)->putJson("/api/v1/summaries/{$summary->id}", [
            'content_html' => '<p dir="rtl" style="color:red;text-align:right;direction:rtl;position:fixed">مرحبا</p>'
                .'<div dir="rtl" style="background:url(javascript:alert(1));text-align:right;direction:rtl">سلام</div>'
                .'<span dir="ltr" style="font-size:90px;direction:ltr">Latin</span>',
        ])->assertStatus(200);

        $stored = $summary->fresh()->content_html;

        $this->assertStringContainsString('<p dir="rtl" style="text-align:right;direction:rtl;">مرحبا</p>', $stored);
        $this->assertStringContainsString('<div dir="rtl" style="text-align:right;direction:rtl;">سلام</div>', $stored);
        $this->assertStringContainsString('<span dir="ltr" style="direction:ltr;">Latin</span>', $stored);
        $this->assertStringNotContainsString('color', $stored);
        $this->assertStringNotContainsString('position', $stored);
        $this->assertStringNotContainsString('background', $stored);
        $this->assertStringNotContainsString('javascript', $stored);
        $this->assertStringNotContainsString('font-size', $stored);
    }

    public function test_it_rejects_invalid_direction_values(): void
    {
        $user = $this->makeUser('owner@example.com');
        $summary = $this->makeSummary($user);

        $this->actingAs($user)->putJson("/api/v1/summaries/{$summary->id}", [
            'content_html' => '<div dir="evil" style="direction:sideways;text-align:expression(alert(1))">Text</div>',
        ])->assertStatus(200);

        $this->assertSame('<div>Text</div>', $summary->fresh()->content_html);
    }

    public function test_it_strips_event_handlers_and_unknown_attributes_from_div_and_span(): void
    {
        $user = $this->makeUser('owner@example.com');
        $summary = $this->makeSummary($user);

        $this->actingAs($user)->putJson("/api/v1/summaries/{$summary->id}", [
            'content_html' => '<div onclick="steal()" class="x" id="y" data-x="1">'
                .'<span onmouseover="steal()" title="t" style="direction:rtl">Safe</span></div>',
        ])->assertStatus(200);

        $stored = $summary->fresh()->content_html;

        $this->assertSame('<div><span style="direction:rtl;">Safe</span></div>', $stored);
        $this->assertStringNotContainsString('steal', $stored);
    }

    public function test_show_returns_html_alongside_markdown(): void
    {
        $user = $this->makeUser('owner@example.com');
        $summary = $this->makeSummary($user, ['content_html' => '<p>Rich</p>']);

        $this->actingAs($user)
            ->getJson("/api/v1/summaries/{$summary->id}")
            ->assertStatus(200)
            ->assertJsonPath('summary.content_markdown', '# Notes')
            ->assertJsonPath('summary.content_html', '<p>Rich</p>');
    }

    public function test_show_returns_null_html_when_not_set(): void
    {
        $user = $this->makeUser('owner@example.com');
        $summary = $this->makeSummary($user);

        $this->actingAs($user)
            ->getJson("/api/v1/summaries/{$summary->id}")
            ->assertStatus(200)
            ->assertJsonPath('summary.content_markdown', '# Notes')
            ->assertJsonPath('summary.content_html', null);
    }

    public function test_index_returns_html_alongside_markdown(): void
    {
        $user = $this->makeUser('owner@example.com');
        $this->makeSummary($user, ['content_html' => '<p>Rich</p>']);

        $this->actingAs($user)
            ->getJson('/api/v1/summaries')
            ->assertStatus(200)
            ->assertJsonPath('data.0.content_markdown', '# Notes')
            ->assertJsonPath('data.0.content_html', '<p>Rich</p>');
    }

    public function test_index_returns_null_html_when_not_set(): void
    {
        $user = $this->makeUser('owner@example.com');
        $this->makeSummary($user);

        $this->actingAs($user)
            ->getJson('/api/v1/summaries')
            ->assertStatus(200)
            ->assertJsonPath('data.0.content_html', null);
    }

    public function test_model_reports_whether_rich_content_exists(): void
    {
        $user = $this->makeUser('owner@example.com');

        $this->assertFalse($this->makeSummary($user)->hasRichContent());
        $this->assertTrue($this->makeSummary(
            $this->makeUser('other@example.com'),
            ['content_html' => '<p>Rich</p>']
        )->hasRichContent());
    }

    public function test_the_ai_pipeline_populates_markdown_and_sanitized_html(): void
    {
        $lecture = $this->makeLecture($this->makeUser('owner@example.com'));

        // Model output is untrusted: it may contain raw HTML and unsafe links.
        $markdown = "# Generated notes\n\n**Key** point\n\n"
            ."<script>alert('md')</script>\n\n"
            ."<img src=x onerror=alert(1)>\n\n"
            .'[bad](javascript:alert(1)) [good](https://example.com)';

        $ai = Mockery::mock(AiService::class);
        $ai->shouldReceive('transcribe')->once()->andReturn('Transcript text');
        $ai->shouldReceive('summarize')->once()->andReturn([
            'content' => $markdown,
            'tokens_used' => 42,
            'model' => 'gemini-test',
        ]);
        $ai->shouldReceive('generateFlashcards')->once()->andReturn([]);

        $notifications = Mockery::mock(NotificationService::class);
        $notifications->shouldReceive('lectureReady')->once();

        (new ProcessLectureJob($lecture))->handle($ai, $notifications);

        $summary = Summary::where('lecture_id', $lecture->id)->sole();

        $this->assertSame($markdown, $summary->content_markdown);

        // The editor and PDF read content_html, so the pipeline seeds it with
        // the rendered markdown, passed through the same `summary` purifier
        // that guards editor saves.
        $html = $summary->content_html;
        $this->assertSame(
            Purify::config('summary')->clean(MarkdownService::toHtml($markdown)),
            $html,
        );
        $this->assertStringContainsString('<h1>Generated notes</h1>', $html);
        $this->assertStringContainsString('<strong>Key</strong>', $html);
        $this->assertStringContainsString('<a href="https://example.com">good</a>', $html);
        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringNotContainsString('<img', $html);
        $this->assertStringNotContainsString('onerror', $html);
        $this->assertStringNotContainsString('alert', $html);
        $this->assertStringNotContainsString('javascript:', $html);
        $this->assertTrue($summary->hasRichContent());
    }

    public function test_pdf_export_renders_the_html_body_when_present(): void
    {
        Storage::fake('private');

        $user = $this->makeUser('owner@example.com');
        $summary = $this->makeSummary($user, [
            'content_html' => '<p><mark>Highlighted</mark></p>',
        ]);

        $path = app(PdfService::class)->generateSummaryPdf($summary->fresh());

        Storage::disk('private')->assertExists($path);
    }

    public function test_pdf_export_falls_back_to_markdown(): void
    {
        Storage::fake('private');

        $user = $this->makeUser('owner@example.com');
        $summary = $this->makeSummary($user);

        $path = app(PdfService::class)->generateSummaryPdf($summary);

        Storage::disk('private')->assertExists($path);
    }

    public function test_pdf_view_prefers_html_over_markdown(): void
    {
        $user = $this->makeUser('owner@example.com');
        $summary = $this->makeSummary($user, ['content_html' => '<p><mark>Rich</mark></p>']);

        $rendered = $this->renderPdfView($summary->fresh());

        $this->assertStringContainsString('<mark>Rich</mark>', $rendered);
        $this->assertStringNotContainsString('# Notes', $rendered);
    }

    public function test_pdf_view_falls_back_to_markdown(): void
    {
        $user = $this->makeUser('owner@example.com');
        $summary = $this->makeSummary($user);

        $rendered = $this->renderPdfView($summary);

        $this->assertStringContainsString('# Notes', $rendered);
    }

    public function test_the_pdf_footer_points_at_the_public_site_not_the_api_host(): void
    {
        config()->set('app.url', 'https://api-staging.example.test');
        config()->set('app.frontend_url', 'https://staging.example.test/');
        $summary = $this->makeSummary($this->makeUser('pdf@example.com'));

        $rendered = $this->renderPdfView($summary);

        $this->assertStringContainsString('Generated by Talimi | https://staging.example.test', $rendered);
        $this->assertStringNotContainsString('api-staging.example.test', $rendered);
    }

    private function renderPdfView(Summary $summary): string
    {
        return view('pdf.summary', app(PdfService::class)->summaryViewData($summary))->render();
    }
}
