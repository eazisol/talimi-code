<?php

namespace App\Jobs;

use App\Models\ZoomWebhookEvent;
use App\Services\Zoom\ZoomWebhookProcessor;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

/** Processes one stored Zoom webhook event on the queue (retried with a back-off; a processed event is never applied twice). */
class ProcessZoomWebhookEventJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 4;

    public function __construct(public readonly int $eventId)
    {
    }

    /** @return array<int,int> */
    public function backoff(): array
    {
        return [10, 60, 300];
    }

    public function handle(ZoomWebhookProcessor $processor): void
    {
        $event = ZoomWebhookEvent::find($this->eventId);
        if (! $event || in_array($event->status, ['processed', 'ignored'], true)) {
            return;
        }
        $event->increment('attempts');
        try {
            $status = $processor->process($event);
            $event->update(['status' => $status, 'processed_at' => now(), 'error' => null]);
        } catch (\Throwable $e) {
            $event->update(['status' => 'failed', 'error' => mb_substr(get_class($e).': '.$e->getMessage(), 0, 180)]);
            report($e);
            throw $e;
        }
    }
}
