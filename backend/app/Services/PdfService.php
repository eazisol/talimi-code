<?php

namespace App\Services;

use App\Models\Summary;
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
            'contentHtml' => $summary->hasRichContent() ? $summary->content_html : null,
            'content' => $summary->content_markdown,
        ];
    }
}
