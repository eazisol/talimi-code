<?php

namespace App\Jobs;

use App\Integrations\Security\Redactor;
use App\Models\WhatsAppSummaryRun;
use App\Services\WhatsAppSummaryService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Turns one WhatsAppSummaryRun into a summary. The job carries only the run id: the transcript, the group and
 * the credentials are all resolved when it executes (so a rotated AI key or a revoked membership is honoured).
 * The summary itself is produced by the shared lecture pipeline (ProcessLectureJob) which has its own retries,
 * quota handling and duplicate protection.
 */
class GenerateWhatsAppSummaryJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 2;

    public int $backoff = 120;

    public int $timeout = 180;

    public function __construct(public readonly int $runId)
    {
    }

    public function handle(WhatsAppSummaryService $service): void
    {
        $run = WhatsAppSummaryRun::find($this->runId);
        if (! $run || ! in_array($run->status, ['queued', 'processing'], true)) {
            return;
        }
        if (! config('services.whatsapp.enabled', false)) {
            $service->fail($run, 'integration_disabled', 'WhatsApp summaries are switched off.');

            return;
        }
        $ai = strtolower((string) config('services.summary_model', 'gemini')) === 'openai'
            ? config('services.openai.api_key') : config('services.gemini.api_key');
        if (blank($ai)) {
            $service->fail($run, 'ai_not_configured', 'The AI provider is not configured.');

            return;
        }

        $service->process($run);
    }

    public function failed(\Throwable $e): void
    {
        $run = WhatsAppSummaryRun::find($this->runId);
        if ($run) {
            app(WhatsAppSummaryService::class)->fail($run, 'job_failed', Redactor::clean($e->getMessage(), [], 200));
        }
    }
}
