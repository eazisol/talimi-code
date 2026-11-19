<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Answers "is anything actually consuming the queue?".
 *
 * A lecture stuck on "queued" looks identical whether the pipeline is busy or
 * whether nobody ever ran `php artisan queue:work`. The database queue driver
 * reserves a row while a worker holds it, so the two cases are distinguishable.
 */
class QueueHealth
{
    /** A job waiting longer than this with nothing reserved suggests no worker. */
    private const STARVED_SECONDS = 120;

    public function snapshot(): array
    {
        if (config('queue.default') !== 'database' || ! Schema::hasTable('jobs')) {
            return [
                'driver' => config('queue.default'),
                'observable' => false,
                'healthy' => null,
                'message' => 'Queue health can only be measured on the database driver.',
            ];
        }

        $pending = (int) DB::table('jobs')->count();
        $reserved = (int) DB::table('jobs')->whereNotNull('reserved_at')->count();
        $oldest = DB::table('jobs')->min('created_at');
        $failed = Schema::hasTable('failed_jobs') ? (int) DB::table('failed_jobs')->count() : 0;

        $waitingSeconds = $oldest ? max(0, now()->getTimestamp() - (int) $oldest) : 0;

        // Work piled up, nothing picked up, and it has been sitting a while.
        $starved = $pending > 0 && $reserved === 0 && $waitingSeconds > self::STARVED_SECONDS;

        return [
            'driver' => 'database',
            'observable' => true,
            'pending' => $pending,
            'reserved' => $reserved,
            'failed' => $failed,
            'oldest_wait_seconds' => $waitingSeconds,
            'healthy' => ! $starved,
            'message' => $starved
                ? "{$pending} job(s) have been waiting with no worker picking them up. Check that `php artisan queue:work` is running."
                : ($pending === 0
                    ? 'Queue is empty.'
                    : "{$pending} job(s) queued, {$reserved} being processed."),
        ];
    }

    /** True when the database queue has pending work that no worker is claiming. */
    public function indicatesStarvation(): bool
    {
        $snapshot = $this->snapshot();

        return $snapshot['observable'] === true && $snapshot['healthy'] === false;
    }

    /**
     * Whether a stalled lecture may be re-queued from a web request.
     *
     * Default (LECTURE_RESCUE_VIA_QUEUE_ONLY=true): only when the queue looks starved.
     * When the flag is false: allow a queue re-dispatch even without starvation evidence.
     * Never run ProcessLectureJob inline in the web/IIS request either way.
     */
    public function mayRescueStalledLectureViaQueue(): bool
    {
        if ($this->indicatesStarvation()) {
            return true;
        }

        $queueOnly = filter_var(
            env('LECTURE_RESCUE_VIA_QUEUE_ONLY', true),
            FILTER_VALIDATE_BOOLEAN
        );

        return ! $queueOnly;
    }
}
