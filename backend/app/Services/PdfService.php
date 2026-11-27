<?php

namespace App\Services;

use App\Models\Summary;
use App\Support\SummaryHtmlGuard;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Support\Facades\Storage;

class PdfService
{
    public function generateSummaryPdf(Summary $summary): string
    {
        $pdf = Pdf::loadView('pdf.summary', $this->summaryViewData($summary));
        $pdf->setPaper('A4', 'portrait');

        $filename = 'summaries/' . date('Y/m') . '/' . $summary->id . '_' . time() . '.pdf';
        Storage::disk('private')->put($filename, $pdf->output());

        return $filename;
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
