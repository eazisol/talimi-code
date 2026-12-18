<?php

namespace Tests\Feature;

use App\Models\Summary;
use App\Services\DiagramRenderer;
use App\Services\MarkdownService;
use App\Services\PdfService;
use Stevebauman\Purify\Facades\Purify;
use Tests\TestCase;

/** AI-3/diagrams: a ```diagram block becomes safe table markup that survives the purifier, editing and the PDF export. */
class DiagramRenderingTest extends TestCase
{
    private const SPEC = '{"type":"flow","nodes":[{"id":"a","label":"Input"},{"id":"b","label":"Process <b>x</b>"},{"id":"c","label":"Output"},{"id":"d","label":"Alone"}],"edges":[{"from":"a","to":"b","label":"feeds"},{"from":"b","to":"c","label":""}]}';

    private function md(): string
    {
        return "Intro paragraph.\n\n```diagram\n".self::SPEC."\n```\n\nAfter paragraph.";
    }

    public function test_diagram_block_becomes_a_table_and_raw_json_never_appears(): void
    {
        $html = MarkdownService::toHtml($this->md());

        $this->assertStringContainsString('<table', $html);
        $this->assertStringContainsString('Input', $html);
        $this->assertStringContainsString('feeds', $html);
        $this->assertStringContainsString('&rarr;', $html);
        $this->assertStringContainsString('Alone', $html);        // unconnected node still shown
        $this->assertStringNotContainsString('"nodes"', $html);
        $this->assertStringNotContainsString('```', $html);
        $this->assertStringNotContainsString('<b>x</b>', $html);  // label tags stripped
        $this->assertStringContainsString('After paragraph.', $html);
    }

    public function test_arrows_follow_reading_direction_for_rtl_languages(): void
    {
        $html = MarkdownService::toHtml($this->md(), true);
        $this->assertStringContainsString('dir="rtl"', $html);
        $this->assertStringContainsString('&larr;', $html);
        $this->assertStringNotContainsString('&rarr;', $html);
    }

    public function test_markup_survives_the_summary_purifier_so_it_survives_save_and_reload(): void
    {
        $once = Purify::config('summary')->clean(MarkdownService::toHtml($this->md()));
        $twice = Purify::config('summary')->clean($once);

        $this->assertSame($once, $twice);
        $this->assertStringContainsString('<table', $once);
        $this->assertStringContainsString('Input', $once);
        $this->assertStringContainsString('background-color', $once);
    }

    public function test_invalid_or_invented_diagrams_are_dropped_not_shown_as_json(): void
    {
        foreach ([
            'not json',
            '{"type":"flow","nodes":[{"id":"a","label":"Only one"}],"edges":[]}',
            '{"type":"flow","nodes":[{"id":"a","label":"A"},{"id":"b","label":"B"}],"edges":[{"from":"a","to":"zzz"}]}',
            '{"type":"flow","nodes":[{"id":"a","label":"A"},{"id":"a","label":"B"}],"edges":[]}',
        ] as $bad) {
            $this->assertNull(DiagramRenderer::render($bad));
            $html = MarkdownService::toHtml("Before\n\n```diagram\n{$bad}\n```\n\nAfter");
            $this->assertStringNotContainsString('nodes', $html);
            $this->assertStringNotContainsString('diagram', $html);
            $this->assertStringContainsString('After', $html);
        }
    }

    public function test_diagram_exports_to_pdf_in_arabic(): void
    {
        $body = Purify::config('summary')->clean(MarkdownService::toHtml(str_replace(['Input', 'Output'], ['المدخلات', 'المخرجات'], $this->md()), true));
        $html = view('pdf.summary', ['summary' => new Summary(['title' => 'ملخص', 'language' => 'ar']), 'lecture' => null, 'course' => null, 'contentHtml' => $body, 'content' => null])->render();
        $pdf = app(PdfService::class)->renderHtml($html);

        $this->assertStringStartsWith('%PDF-', $pdf);
        $this->assertGreaterThan(20000, strlen($pdf));
    }
}
