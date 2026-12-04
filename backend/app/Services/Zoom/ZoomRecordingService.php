<?php

namespace App\Services\Zoom;

use App\Models\User;
use App\Models\ZoomMeeting;
use App\Models\ZoomRecording;
use App\Services\NotificationService;
use App\Services\ProviderAccess;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;

/**
 * Recording consent, status, sharing and authorized access.
 *
 *  - NOTHING is recorded without the student's consent: Zoom's auto-recording is switched to "cloud" only after the student agrees,
 *    and a recording Zoom made anyway is blocked (never imported, never shown) by {@see ZoomRecordingProcessor}.
 *  - A recording is private by default. Only the provider manages it; the student sees it only while the provider has shared it and
 *    the student's consent stands. Revoking or withdrawing consent stops access through Talimi at once (every request re-checks).
 *  - Zoom links and tokens never leave the server: files are streamed through a short-lived signed Talimi URL that is bound to the
 *    person it was issued to and re-authorized on every request.
 */
class ZoomRecordingService
{
    public function __construct(private readonly NotificationService $notifications, private readonly ProviderAccess $access, private readonly ZoomMeetingService $meetings)
    {
    }

    public static function enabled(): bool
    {
        return (bool) config('services.zoom.recording_enabled', false);
    }

    /** Provider asks the student for permission to record. */
    public function requestConsent(User $provider, ZoomMeeting $meeting): ZoomMeeting
    {
        abort_unless($meeting->provider_id === $provider->id, 403);
        $this->access->assertActive($provider);
        if (! self::enabled()) {
            throw new HttpResponseException(response()->json(['message' => 'Cloud recording is not enabled by the administrator.', 'code' => 'ZOOM_RECORDING_DISABLED'], 422));
        }
        $this->assertBeforeStart($meeting);
        if ($meeting->recording_consent === 'granted' || $meeting->recording_consent === 'requested') {
            return $meeting; // already asked / already agreed: never ask twice
        }
        $meeting->update(['recording_consent' => 'requested', 'recording_requested_at' => now(), 'recording_status' => 'awaiting_consent']);
        $this->meetings->event($meeting, $provider, 'recording_requested');
        $this->notify($meeting->student, $meeting, 'meeting.recording_requested', 'Recording permission', $provider->name.' asks your permission to record the video meeting. You can allow or decline in the chat.', $provider);

        return $meeting->fresh();
    }

    /** Student decides. "grant" switches Zoom's cloud recording on for this meeting only; "deny"/"withdraw" switch it off. */
    public function respond(User $student, ZoomMeeting $meeting, string $decision): ZoomMeeting
    {
        abort_unless($meeting->student_id === $student->id, 403, 'Only the student can answer a recording request.');
        if ($decision === 'grant') {
            if ($meeting->recording_consent !== 'requested') {
                throw ValidationException::withMessages(['decision' => 'There is no open recording request.']);
            }
            $this->assertBeforeStart($meeting);
            $this->setZoomRecording($meeting, 'cloud');
            $meeting->update(['recording_consent' => 'granted', 'recording_consent_at' => now(), 'recording_status' => 'consented']);
            $this->meetings->event($meeting, $student, 'recording_consent_granted');
            $this->notify($meeting->provider, $meeting, 'meeting.recording_consent', 'Recording allowed', $student->name.' allowed the recording of the video meeting.', $student);
        } elseif (in_array($decision, ['deny', 'withdraw'], true)) {
            if (! in_array($meeting->recording_consent, ['requested', 'granted'], true)) {
                return $meeting;
            }
            if (in_array($meeting->status, ['scheduled', 'ready'], true)) {
                $this->setZoomRecording($meeting, 'none');
            }
            $final = $decision === 'deny' ? 'denied' : 'withdrawn';
            // A withdrawn consent also closes access to anything already recorded (the recording is blocked from now on).
            $meeting->update(['recording_consent' => $final, 'recording_consent_at' => now(), 'recording_status' => $meeting->recording_status === 'available' ? 'blocked' : 'none', 'recording_shared_at' => null, 'recording_revoked_at' => $meeting->recording_shared_at ? now() : $meeting->recording_revoked_at]);
            \App\Models\ZoomMeetingSummary::where('zoom_meeting_id', $meeting->id)->whereNotNull('shared_at')->whereNull('revoked_at')->update(['revoked_at' => now()]);
            $this->meetings->event($meeting, $student, 'recording_consent_'.$final);
            $this->notify($meeting->provider, $meeting, 'meeting.recording_consent', 'Recording not allowed', $student->name.' did not allow the recording of the video meeting.', $student);
        } else {
            throw ValidationException::withMessages(['decision' => 'Unknown decision.']);
        }

        return $meeting->fresh();
    }

    public function share(User $provider, ZoomMeeting $meeting): ZoomMeeting
    {
        abort_unless($meeting->provider_id === $provider->id, 403);
        $this->access->assertActive($provider);
        if ($meeting->recording_status !== 'available' || $meeting->recording_consent !== 'granted') {
            throw new HttpResponseException(response()->json(['message' => 'Only an available recording that the student agreed to can be shared.', 'code' => 'RECORDING_NOT_SHAREABLE'], 422));
        }
        $was = $meeting->recordingShared();
        $meeting->update(['recording_shared_at' => $was ? $meeting->recording_shared_at : now(), 'recording_revoked_at' => null]);
        if (! $was) {
            $this->meetings->event($meeting, $provider, 'recording_shared');
            $this->notify($meeting->student, $meeting, 'meeting.recording_shared', 'Meeting recording shared', $provider->name.' shared the recording of your video meeting.', $provider);
        }

        return $meeting->fresh();
    }

    public function revoke(User $provider, ZoomMeeting $meeting): ZoomMeeting
    {
        abort_unless($meeting->provider_id === $provider->id, 403);
        if ($meeting->recording_shared_at && ! $meeting->recording_revoked_at) {
            $meeting->update(['recording_revoked_at' => now()]);
            $this->meetings->event($meeting, $provider, 'recording_revoked');
        }

        return $meeting->fresh();
    }

    /** A short-lived link for ONE person; re-authorized when it is used. */
    public function link(User $user, ZoomMeeting $meeting, ZoomRecording $file, bool $download): string
    {
        $this->assertMayAccess($user->id, $meeting, $file);

        return URL::temporarySignedRoute('zoom.recording.stream', now()->addMinutes(10), ['file' => $file->id, 'u' => $user->id, 'd' => $download ? 1 : 0]);
    }

    public function assertMayAccess(int $userId, ZoomMeeting $meeting, ZoomRecording $file): void
    {
        abort_unless($file->zoom_meeting_id === $meeting->id && $file->status === 'available' && $meeting->recordingVisibleTo($userId), 403, 'This recording is not available to you.');
        abort_unless(User::whereKey($userId)->where('status', 'active')->exists(), 403);
    }

    /** @return array{status: int, headers: array<string,string>, body: \Psr\Http\Message\StreamInterface} */
    public function open(ZoomMeeting $meeting, ZoomRecording $file, ?string $range): array
    {
        $api = ZoomApi::fromConfig();
        try {
            $detail = $api->recordingDetail($meeting->zoom_uuid ?: (string) $meeting->zoom_meeting_id);
            $match = collect((array) ($detail['recording_files'] ?? []))->firstWhere('id', $file->zoom_file_id);
            $url = (string) ($match['download_url'] ?? '');
            if ($url === '') {
                throw new ZoomApiException('The recording file is no longer in Zoom.', 404, 'gone');
            }

            return $api->openDownload($url, $range);
        } catch (ZoomApiException $e) {
            if ($e->status === 404) {
                $file->update(['status' => 'removed']);
                if (! $meeting->recordings()->where('status', 'available')->exists()) {
                    $meeting->update(['recording_status' => 'removed']);
                }
            }
            report($e);
            throw new HttpResponseException(response()->json(['message' => 'The recording could not be opened right now.', 'code' => 'ZOOM_UNAVAILABLE'], $e->status === 404 ? 404 : 502));
        }
    }

    private function setZoomRecording(ZoomMeeting $meeting, string $mode): void
    {
        $this->meetings->assertReady();
        try {
            ZoomApi::fromConfig()->setAutoRecording((string) $meeting->zoom_meeting_id, $mode);
        } catch (ZoomApiException $e) {
            report($e);
            throw new HttpResponseException(response()->json(['message' => 'Zoom could not change the recording setting. Nothing was changed.', 'code' => 'ZOOM_UNAVAILABLE'], 502));
        }
    }

    private function assertBeforeStart(ZoomMeeting $meeting): void
    {
        if (! in_array($meeting->status, ['scheduled', 'ready'], true) || ! $meeting->zoom_meeting_id) {
            throw new HttpResponseException(response()->json(['message' => 'Recording can only be arranged before the meeting starts.', 'code' => 'RECORDING_TOO_LATE'], 422));
        }
    }

    private function notify(?User $user, ZoomMeeting $meeting, string $type, string $title, string $body, User $actor): void
    {
        if ($user) {
            $url = ($user->role === 'mentor' ? '/mentor/messages?c=' : '/messages?c=').$meeting->conversation_id;
            $this->notifications->create($user, $type, $title, $body, $url, ['conversation_id' => $meeting->conversation_id, 'meeting' => $meeting->public_id], $actor);
        }
    }
}
