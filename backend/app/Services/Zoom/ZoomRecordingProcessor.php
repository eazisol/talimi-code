<?php

namespace App\Services\Zoom;

use App\Models\User;
use App\Models\ZoomMeeting;
use App\Models\ZoomRecording;
use App\Models\ZoomWebhookEvent;
use App\Services\NotificationService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Recording webhooks. A recording is imported (metadata only) ONLY when the student consented. A recording that Zoom made without
 * Talimi's consent (for example an account-wide auto-record setting) is blocked: never listed, never shareable, never streamed.
 */
class ZoomRecordingProcessor
{
    private const KEEP_TYPES = ['MP4', 'M4A', 'TRANSCRIPT', 'CHAT', 'CC', 'TIMELINE'];

    public function __construct(private readonly NotificationService $notifications)
    {
    }

    /** @return 'processed'|'ignored' */
    public function process(ZoomWebhookEvent $event): string
    {
        $meeting = $event->zoom_meeting_id ? ZoomMeeting::where('zoom_meeting_id', $event->zoom_meeting_id)->first() : null;
        if (! $meeting) {
            return 'ignored';
        }
        $object = (array) ($event->payload['object'] ?? []);

        return DB::transaction(function () use ($event, $meeting, $object) {
            $meeting = ZoomMeeting::whereKey($meeting->id)->lockForUpdate()->first();
            match ($event->event) {
                'recording.started', 'recording.resumed' => $this->started($meeting),
                'recording.completed', 'recording.transcript_completed' => $this->completed($meeting, $object),
                'recording.deleted', 'recording.trashed' => $this->removed($meeting, $object),
                'recording.recovered' => $this->recovered($meeting),
                default => null,
            };

            return in_array($event->event, ['recording.started', 'recording.resumed', 'recording.completed', 'recording.transcript_completed', 'recording.deleted', 'recording.trashed', 'recording.recovered'], true) ? 'processed' : 'ignored';
        });
    }

    private function consented(ZoomMeeting $m): bool
    {
        return $m->recording_consent === 'granted';
    }

    private function block(ZoomMeeting $m, string $why): void
    {
        if ($m->recording_status !== 'blocked') {
            $m->update(['recording_status' => 'blocked', 'recording_shared_at' => null]);
            app(ZoomMeetingService::class)->event($m, null, 'recording_blocked', ['why' => $why]);
            if ($provider = User::find($m->provider_id)) {
                $this->notifications->create($provider, 'meeting.recording_blocked', 'Recording not available in Talimi',
                    'Zoom recorded this meeting without the student\'s consent in Talimi, so Talimi keeps it hidden. Delete it in Zoom if it should not exist.', null,
                    ['conversation_id' => $m->conversation_id, 'meeting' => $m->public_id]);
            }
        }
    }

    private function started(ZoomMeeting $m): void
    {
        if (! $this->consented($m)) {
            $this->block($m, 'no_consent');

            return;
        }
        if (in_array($m->recording_status, ['consented', 'processing', 'none'], true)) {
            $m->update(['recording_status' => 'recording']);
        }
    }

    private function completed(ZoomMeeting $m, array $object): void
    {
        if (! $this->consented($m)) {
            $this->block($m, 'no_consent');

            return;
        }
        $added = 0;
        foreach ((array) ($object['recording_files'] ?? []) as $file) {
            $type = strtoupper((string) ($file['file_type'] ?? ''));
            $id = (string) ($file['id'] ?? '');
            if ($id === '' || ! in_array($type, self::KEEP_TYPES, true) || ($file['status'] ?? 'completed') !== 'completed') {
                continue;
            }
            $row = ZoomRecording::firstOrNew(['zoom_meeting_id' => $m->id, 'zoom_file_id' => mb_substr($id, 0, 80)]);
            $row->fill([
                'recording_type' => isset($file['recording_type']) ? mb_substr((string) $file['recording_type'], 0, 60) : null, 'file_type' => $type,
                'file_size' => isset($file['file_size']) ? (int) $file['file_size'] : null, 'status' => 'available',
                'recorded_at' => isset($file['recording_start']) ? CarbonImmutable::parse($file['recording_start']) : null,
            ])->save();
            $added++;
        }
        if ($added === 0 && ! $m->recordings()->where('status', 'available')->exists()) {
            return;
        }
        $first = $m->recording_status !== 'available';
        // Zoom's own share link is a separate door to the same file: tell the provider, never use or show it.
        $external = false;
        try {
            $detail = ZoomApi::fromConfig()->recordingDetail($m->zoom_uuid ?: (string) $m->zoom_meeting_id);
            $external = ! empty($detail['share_url']);
        } catch (\Throwable) {
        }
        $m->update(['recording_status' => 'available', 'recording_external_share' => $external]);
        if ($first) {
            app(ZoomMeetingService::class)->event($m, null, 'recording_available', ['files' => $added]);
            if ($provider = User::find($m->provider_id)) {
                $this->notifications->create($provider, 'meeting.recording_ready', 'Meeting recording ready', 'The recording of your video meeting is ready. It stays private until you share it.',
                    ($provider->role === 'mentor' ? '/mentor/messages?c=' : '/messages?c=').$m->conversation_id, ['conversation_id' => $m->conversation_id, 'meeting' => $m->public_id]);
            }
        }
    }

    private function removed(ZoomMeeting $m, array $object): void
    {
        $ids = collect((array) ($object['recording_files'] ?? []))->pluck('id')->filter()->map(fn ($i) => (string) $i)->all();
        $q = ZoomRecording::where('zoom_meeting_id', $m->id);
        // No file list = the whole meeting's recording was deleted in Zoom.
        $ids === [] ? $q->update(['status' => 'removed']) : $q->whereIn('zoom_file_id', $ids)->update(['status' => 'removed']);
        if (! $m->recordings()->where('status', 'available')->exists()) {
            $m->update(['recording_status' => 'removed', 'recording_shared_at' => null]);
            app(ZoomMeetingService::class)->event($m, null, 'recording_removed');
        }
    }

    private function recovered(ZoomMeeting $m): void
    {
        if (! $this->consented($m)) {
            return;
        }
        ZoomRecording::where('zoom_meeting_id', $m->id)->where('status', 'removed')->update(['status' => 'available']);
        if ($m->recordings()->where('status', 'available')->exists()) {
            $m->update(['recording_status' => 'available']);
        }
    }
}
