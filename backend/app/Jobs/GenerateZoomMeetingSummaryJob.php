<?php

namespace App\Jobs;

use App\Exceptions\AiQuotaExhaustedException;
use App\Exceptions\AiRateLimitedException;
use App\Models\ZoomMeetingSummary;
use App\Services\Zoom\ZoomSummaryService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/**
 * Builds the AI summary of one meeting. A quota failure is NOT retried automatically (the provider presses Retry later); a temporary
 * rate limit is retried a few times with a back-off. Each attempt that reaches the provider is recorded with its real usage and cost.
 */
class GenerateZoomMeetingSummaryJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 3;

    public function __construct(public readonly int $summaryId)
    {
    }

    /** @return array<int,int> */
    public function backoff(): array
    {
        return [60, 300];
    }

    public function handle(ZoomSummaryService $service): void
    {
        $summary = ZoomMeetingSummary::find($this->summaryId);
        if (! $summary || ! in_array($summary->status, ['queued', 'processing'], true)) {
            return; // already ready/failed, or cancelled: never generate twice
        }
        try {
            $service->generate($summary);
        } catch (AiQuotaExhaustedException) {
            $summary->update(['status' => 'quota', 'stage' => null, 'error_code' => 'AI_QUOTA_EXHAUSTED']);
        } catch (AiRateLimitedException $e) {
            if ($this->attempts() < $this->tries) {
                $summary->update(['status' => 'queued', 'stage' => null]);
                $this->release($this->backoff()[$this->attempts() - 1] ?? 300);

                return;
            }
            $summary->update(['status' => 'failed', 'stage' => null, 'error_code' => 'AI_RATE_LIMITED']);
        } catch (\Throwable $e) {
            report($e);
            $summary->update(['status' => 'failed', 'stage' => null, 'error_code' => $e instanceof \App\Services\Zoom\ZoomSummaryException ? $e->reason : 'AI_GENERATION_FAILED']);
        }
    }
}
