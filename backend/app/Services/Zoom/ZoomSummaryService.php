<?php

namespace App\Services\Zoom;

use App\Jobs\GenerateZoomMeetingSummaryJob;
use App\Models\User;
use App\Models\ZoomMeeting;
use App\Models\ZoomMeetingSummary;
use App\Services\AiService;
use App\Services\AiUsageRecorder;
use App\Services\NotificationService;
use App\Services\ProviderAccess;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\ValidationException;

/**
 * AI summary of an AUTHORIZED meeting recording's transcript (the student agreed to the recording; the recording is available).
 * The transcript is fetched through Talimi (never a Zoom link), summarised by the configured AI provider and kept encrypted. The
 * provider reviews/edits it and shares it independently of the recording; sharing can be revoked.
 *
 * Source: Zoom's cloud-recording TRANSCRIPT file ("Audio transcript" setting of the Zoom account). When the meeting has only audio and
 * no transcript, the summary is refused with a clear reason: nothing is guessed and no audio is sent to an AI without a transcript.
 */
class ZoomSummaryService
{
    private const MAX_TRANSCRIPT_BYTES = 600_000;
    private const MAX_PROMPT_CHARS = 60_000;

    public function __construct(private readonly NotificationService $notifications, private readonly ProviderAccess $access, private readonly ZoomMeetingService $meetings)
    {
    }

    public function state(ZoomMeeting $meeting): ZoomMeetingSummary
    {
        return ZoomMeetingSummary::firstOrCreate(['zoom_meeting_id' => $meeting->id], ['status' => 'none']);
    }

    /** Queues generation once. A repeated click while it is queued/processing, or after it is ready, changes nothing. */
    public function request(User $provider, ZoomMeeting $meeting, bool $force = false): ZoomMeetingSummary
    {
        abort_unless($meeting->provider_id === $provider->id, 403);
        $this->access->assertActive($provider);
        $this->assertAuthorized($meeting);
        $summary = $this->state($meeting);
        if (in_array($summary->status, ['queued', 'processing'], true) || ($summary->status === 'ready' && ! $force)) {
            return $summary;
        }
        if ($summary->status === 'ready' && $summary->edited) {
            throw new HttpResponseException(response()->json(['message' => 'The summary was edited. Regenerating would replace your edits.', 'code' => 'SUMMARY_EDITED'], 422));
        }
        $summary->update(['status' => 'queued', 'stage' => null, 'error_code' => null]);
        $this->meetings->event($meeting, $provider, 'summary_requested');
        GenerateZoomMeetingSummaryJob::dispatch($summary->id);

        return $summary->fresh();
    }

    public function generate(ZoomMeetingSummary $summary): void
    {
        $meeting = $summary->meeting;
        $this->assertAuthorized($meeting);
        $summary->update(['status' => 'processing', 'stage' => 'fetching_transcript']);
        $summary->increment('attempts');

        $text = $this->transcriptText($meeting);
        $summary->update(['stage' => 'summarizing']);
        $prompt = 'Summarise this recorded tutoring meeting for the student. Use short sections: Topics covered, Key explanations, Decisions, Action items for the student. '
            .'Write in the language of the transcript. Do not invent anything that is not in the transcript. At most 300 words.';
        $answer = AiUsageRecorder::attributed(['feature' => 'meeting_summary', 'user_id' => $meeting->provider_id], fn () => app(AiService::class)->answerQuestion(mb_substr($text, 0, self::MAX_PROMPT_CHARS), $prompt));
        $answer = trim($answer);
        if (mb_strlen($answer) < 20) {
            throw new ZoomSummaryException('The AI returned almost no text.', 'AI_EMPTY');
        }
        $summary->update(['status' => 'ready', 'stage' => null, 'summary_text' => $answer, 'edited' => false, 'error_code' => null, 'generated_at' => now(), 'shared_at' => null, 'revoked_at' => null]);
        $this->meetings->event($meeting, null, 'summary_ready');
        if ($provider = User::find($meeting->provider_id)) {
            $this->notifications->create($provider, 'meeting.summary_ready', 'Meeting summary ready', 'The AI summary of your video meeting is ready for your review. It stays private until you share it.',
                ($provider->role === 'mentor' ? '/mentor/messages?c=' : '/messages?c=').$meeting->conversation_id, ['conversation_id' => $meeting->conversation_id, 'meeting' => $meeting->public_id]);
        }
    }

    public function edit(User $provider, ZoomMeeting $meeting, string $text): ZoomMeetingSummary
    {
        abort_unless($meeting->provider_id === $provider->id, 403);
        $summary = $this->state($meeting);
        if ($summary->status !== 'ready') {
            throw ValidationException::withMessages(['summary_text' => 'There is no summary to edit yet.']);
        }
        $summary->update(['summary_text' => trim($text), 'edited' => true]);
        $this->meetings->event($meeting, $provider, 'summary_edited');

        return $summary->fresh();
    }

    public function share(User $provider, ZoomMeeting $meeting): ZoomMeetingSummary
    {
        abort_unless($meeting->provider_id === $provider->id, 403);
        $summary = $this->state($meeting);
        if ($summary->status !== 'ready' || $meeting->recording_consent !== 'granted') {
            throw new HttpResponseException(response()->json(['message' => 'Only a ready summary of a meeting the student agreed to record can be shared.', 'code' => 'SUMMARY_NOT_SHAREABLE'], 422));
        }
        $was = $summary->isShared();
        $summary->update(['shared_at' => $was ? $summary->shared_at : now(), 'revoked_at' => null]);
        if (! $was) {
            $this->meetings->event($meeting, $provider, 'summary_shared');
            if ($student = User::find($meeting->student_id)) {
                $this->notifications->create($student, 'meeting.summary_shared', 'Meeting summary shared', $provider->name.' shared the summary of your video meeting.',
                    '/messages?c='.$meeting->conversation_id, ['conversation_id' => $meeting->conversation_id, 'meeting' => $meeting->public_id], $provider);
            }
        }

        return $summary->fresh();
    }

    public function revoke(User $provider, ZoomMeeting $meeting): ZoomMeetingSummary
    {
        abort_unless($meeting->provider_id === $provider->id, 403);
        $summary = $this->state($meeting);
        if ($summary->shared_at && ! $summary->revoked_at) {
            $summary->update(['revoked_at' => now()]);
            $this->meetings->event($meeting, $provider, 'summary_revoked');
        }

        return $summary->fresh();
    }

    public function visibleTo(ZoomMeeting $meeting, ZoomMeetingSummary $summary, int $userId): bool
    {
        if ($summary->status !== 'ready') {
            return false;
        }
        if ($meeting->provider_id === $userId) {
            return true;
        }

        return $meeting->student_id === $userId && $meeting->recording_consent === 'granted' && $summary->isShared();
    }

    private function assertAuthorized(ZoomMeeting $meeting): void
    {
        if ($meeting->recording_consent !== 'granted' || $meeting->recording_status !== 'available') {
            throw new HttpResponseException(response()->json(['message' => 'A summary needs an available recording that the student agreed to.', 'code' => 'SUMMARY_NOT_AUTHORIZED'], 422));
        }
    }

    private function transcriptText(ZoomMeeting $meeting): string
    {
        $file = $meeting->recordings()->where('status', 'available')->whereIn('file_type', ['TRANSCRIPT', 'CC'])->orderByRaw("CASE file_type WHEN 'TRANSCRIPT' THEN 0 ELSE 1 END")->first();
        if (! $file) {
            throw new ZoomSummaryException('This meeting has no transcript.', 'NO_TRANSCRIPT');
        }
        $api = ZoomApi::fromConfig();
        try {
            $detail = $api->recordingDetail($meeting->zoom_uuid ?: (string) $meeting->zoom_meeting_id);
            $url = (string) (collect((array) ($detail['recording_files'] ?? []))->firstWhere('id', $file->zoom_file_id)['download_url'] ?? '');
            if ($url === '') {
                throw new ZoomSummaryException('The transcript is no longer in Zoom.', 'TRANSCRIPT_GONE');
            }
            $opened = $api->openDownload($url);
        } catch (ZoomApiException $e) {
            throw new ZoomSummaryException('Zoom could not give the transcript.', 'ZOOM_UNAVAILABLE');
        }
        $raw = '';
        $body = $opened['body'];
        while (! $body->eof() && strlen($raw) < self::MAX_TRANSCRIPT_BYTES) {
            $raw .= $body->read(65536);
        }
        $text = self::cleanTranscript($raw);
        if (mb_strlen($text) < 40) {
            throw new ZoomSummaryException('The transcript is empty.', 'NO_TRANSCRIPT');
        }

        return $text;
    }

    /** WebVTT -> plain "Speaker: text" lines (cue numbers, timestamps and the header are dropped). */
    public static function cleanTranscript(string $raw): string
    {
        $out = [];
        foreach (preg_split('/\R/', $raw) ?: [] as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, 'WEBVTT') || preg_match('/^\d+$/', $line) || preg_match('/-->/', $line) || str_starts_with($line, 'NOTE')) {
                continue;
            }
            $out[] = $line;
        }

        return implode("\n", $out);
    }
}
