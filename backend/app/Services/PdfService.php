<?php

namespace App\Services;

use App\Models\Summary;
use App\Support\SummaryHtmlGuard;
use Illuminate\Support\Facades\Storage;

class PdfService
{
    public function generateSummaryPdf(Summary $summary): string
    {
        $html = view('pdf.summary', $this->summaryViewData($summary))->render();

        $filename = 'summaries/' . date('Y/m') . '/' . $summary->id . '_' . time() . '.pdf';
        Storage::disk('private')->put($filename, $this->renderHtml($html));

        return $filename;
    }

    /**
     * STUDENT-L-8: mPDF does the Arabic shaping and the Hebrew/Arabic bidirectional layout that dompdf could not
     * (letters came out detached and reversed). One embedded font (DejaVu Sans, bundled with mPDF) covers Latin,
     * Hebrew and Arabic, so mixed-language text and the punctuation around it never falls back to a font without glyphs.
     * Remote resources stay off: images are read from disk only (see forPdf()).
     */
    public function renderHtml(string $html): string
    {
        $tmp = storage_path('app/mpdf');
        if (! is_dir($tmp)) {
            mkdir($tmp, 0775, true);
        }

        $mpdf = new \Mpdf\Mpdf([
            'mode' => 'utf-8',
            'format' => 'A4',
            'orientation' => 'P',
            'default_font' => 'dejavusans',
            'default_font_size' => 9,
            'margin_left' => 15,
            'margin_right' => 15,
            'margin_top' => 15,
            'margin_bottom' => 15,
            'tempDir' => $tmp,
            'allow_output_buffering' => true,
        ]);
        $mpdf->autoScriptToLang = false;
        $mpdf->autoLangToFont = false;
        $mpdf->useSubstitutions = true;
        $mpdf->showImageErrors = false;
        $mpdf->curlAllowUnsafeSslRequests = false;
        $mpdf->WriteHTML($html);

        return $mpdf->Output('', \Mpdf\Output\Destination::STRING_RETURN);
    }

    public function getDownloadUrl(string $path): string
    {
        return Storage::disk('private')->url($path);
    }

    /**
     * The PDF renderer never fetches remote URLs (enable_remote is false), so the images Talimi stored for
     * a summary are pointed at their file on disk, and anything else is dropped (also for rows saved
     * before the guard existed).
     */
    private function forPdf(?string $html): ?string
    {
        $html = SummaryHtmlGuard::restrict($html);
        if (! $html) {
            return $html;
        }

        return preg_replace_callback('/(<img\b[^>]*\ssrc=")([^"]*)(")/i', function (array $m) {
            $local = SummaryHtmlGuard::localPathFor($m[2]);

            return $local && is_file($local) ? $m[1].$local.$m[3] : $m[1].$m[2].$m[3];
        }, $html);
    }

    /**
     * Resolves the body to render, preferring the saved rich-text over the
     * markdown. Public so share rendering can reuse the same resolution.
     */
    public function summaryViewData(Summary $summary): array
    {
        $lecture = $summary->lecture;

        return [
            'summary' => $summary,
            'lecture' => $lecture,
            'course' => $lecture?->course,
            'contentHtml' => $summary->hasRichContent() ? $this->forPdf($summary->content_html) : null,
            'content' => $summary->content_markdown,
        ];
    }
}
