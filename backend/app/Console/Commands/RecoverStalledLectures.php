<?php

namespace App\Console\Commands;

use App\Enums\LectureStatus;
use App\Models\Lecture;
use App\Services\LectureRetry;
use Illuminate\Console\Command;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Log;

/**
 * Re-queues lectures left in Transcribing/Summarizing after the worker heartbeat expired.
 *
 * Uses LectureRetry (Queued reset + ProcessLectureJob dispatch) so claimLectureForProcessing
 * accepts the job on attempt 1. Schedule withoutOverlapping; do not start Windows workers here.
 */
class RecoverStalledLectures extends Command
{
    protected $signature = 'lectures:recover-stalled
                            {--dry-run : List stalled lectures without re-queuing}
                            {--limit=50 : Maximum lectures to recover in one run}';

    protected $description = 'Re-queue lectures stuck in Transcribing/Summarizing with an expired worker heartbeat';

    public function handle(LectureRetry $retry): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $limit = max(1, (int) $this->option('limit'));

        $cutoff = now()->subSeconds(Lecture::HEARTBEAT_TIMEOUT_SECONDS);

        $candidates = Lecture::query()
            ->whereIn('status', [
                LectureStatus::Transcribing->value,
                LectureStatus::Summarizing->value,
            ])
            ->where(function ($q) use ($cutoff) {
                // No heartbeat yet, or last check-in older than the stall window.
                $q->whereNull('heartbeat_at')
                    ->orWhere('heartbeat_at', '<=', $cutoff);
            })
            ->orderBy('id')
            ->limit($limit)
            ->get();

        $requeued = 0;
        $skipped = 0;

        foreach ($candidates as $lecture) {
            if (! $retry->isStalled($lecture) || ! $retry->canRetry($lecture)) {
                $skipped++;
                $this->line("Skip #{$lecture->id} ({$lecture->status->value})");

                continue;
            }

            if ($dryRun) {
                $this->line("Would re-queue #{$lecture->id} ({$lecture->status->value}, heartbeat_at=".
                    optional($lecture->heartbeat_at)->toIso8601String().')');
                $requeued++;

                continue;
            }

            try {
                $retry->retry($lecture, null);
                $requeued++;
                $this->line("Re-queued #{$lecture->id}");
            } catch (HttpResponseException $e) {
                $skipped++;
                Log::info('Stalled lecture recovery refused', [
                    'lecture_id' => $lecture->id,
                    'status' => $lecture->status->value,
                ]);
                $this->line("Skip #{$lecture->id} (not retryable)");
            }
        }

        $this->info(sprintf(
            '%s %d stalled lecture(s); skipped %d.',
            $dryRun ? 'Would re-queue' : 'Re-queued',
            $requeued,
            $skipped,
        ));

        return self::SUCCESS;
    }
}
