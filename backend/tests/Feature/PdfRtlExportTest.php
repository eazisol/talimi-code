<?php

namespace Tests\Feature;

use App\Models\Summary;
use App\Services\PdfService;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** STUDENT-L-8: Hebrew and Arabic exports are rendered by mPDF (shaping + bidi) with an embedded font, not dompdf. */
class PdfRtlExportTest extends TestCase
{
    #[DataProvider('languages')]
    public function test_rtl_summaries_render_to_a_valid_pdf_with_an_embedded_font(string $lang, string $title, string $body): void
    {
        $summary = new Summary(['title' => $title, 'language' => $lang]);
        $html = view('pdf.summary', ['summary' => $summary, 'lecture' => null, 'course' => null, 'contentHtml' => $body, 'content' => null])->render();

        $this->assertStringContainsString('dir="rtl"', $html);
        $pdf = app(PdfService::class)->renderHtml($html);

        $this->assertStringStartsWith('%PDF-', $pdf);
        $this->assertStringContainsString('DejaVuSans', $pdf, 'the Hebrew/Arabic-capable font must be embedded');
        $this->assertGreaterThan(20000, strlen($pdf));
    }

    public static function languages(): array
    {
        return [
            'arabic mixed with English and a table' => ['ar', 'ملخص المحاضرة', '<p>الخوارزمية <b>Binary Search</b> O(log n)</p><table><tr><td>مكدس</td><td>Stack</td></tr></table>'],
            'hebrew mixed with English and a list' => ['he', 'סיכום הרצאה', '<p>אלגוריתם <b>Binary Search</b> O(log n)</p><ul><li>נקודה</li></ul>'],
        ];
    }

    public function test_english_summary_stays_left_to_right(): void
    {
        $html = view('pdf.summary', ['summary' => new Summary(['title' => 'T', 'language' => 'en']), 'lecture' => null, 'course' => null, 'contentHtml' => '<p>x</p>', 'content' => null])->render();
        $this->assertStringContainsString('dir="ltr"', $html);
    }
}
