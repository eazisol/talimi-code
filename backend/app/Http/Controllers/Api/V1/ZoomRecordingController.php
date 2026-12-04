<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\ZoomMeeting;
use App\Models\ZoomRecording;
use App\Services\Zoom\ZoomRecordingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Recording consent, state, sharing and streaming for one meeting. No Zoom link or token is ever returned. */
class ZoomRecordingController extends Controller
{
    public function __construct(private readonly ZoomRecordingService $recordings)
    {
    }

    public function show(Request $request, string $meeting): JsonResponse
    {
        $m = $this->meeting($request, $meeting);

        return response()->json(['data' => $this->present($m, $request->user()->id)]);
    }

    public function requestConsent(Request $request, string $meeting): JsonResponse
    {
        $m = $this->recordings->requestConsent($request->user(), $this->meeting($request, $meeting));

        return response()->json(['data' => $this->present($m, $request->user()->id)]);
    }

    public function respond(Request $request, string $meeting): JsonResponse
    {
        $data = $request->validate(['decision' => ['required', 'in:grant,deny,withdraw']]);
        $m = $this->recordings->respond($request->user(), $this->meeting($request, $meeting), $data['decision']);

        return response()->json(['data' => $this->present($m, $request->user()->id)]);
    }

    public function share(Request $request, string $meeting): JsonResponse
    {
        return response()->json(['data' => $this->present($this->recordings->share($request->user(), $this->meeting($request, $meeting)), $request->user()->id)]);
    }

    public function revoke(Request $request, string $meeting): JsonResponse
    {
        return response()->json(['data' => $this->present($this->recordings->revoke($request->user(), $this->meeting($request, $meeting)), $request->user()->id)]);
    }

    /** A 10-minute signed link for the signed-in person (play inline or download). */
    public function link(Request $request, string $meeting, int $file): JsonResponse
    {
        $m = $this->meeting($request, $meeting);
        $f = ZoomRecording::where('zoom_meeting_id', $m->id)->findOrFail($file);
        $url = $this->recordings->link($request->user(), $m, $f, $request->boolean('download'));

        return response()->json(['data' => ['url' => $url]])->header('Cache-Control', 'no-store, private');
    }

    /** Signed stream. The signature binds the person and every request is authorized again, so revoking stops access at once. */
    public function stream(Request $request, int $file): StreamedResponse
    {
        $f = ZoomRecording::with('meeting')->findOrFail($file);
        $meeting = $f->meeting;
        $this->recordings->assertMayAccess((int) $request->query('u'), $meeting, $f);
        $opened = $this->recordings->open($meeting, $f, $request->header('Range'));

        $disposition = $request->boolean('d') ? 'attachment' : 'inline';
        $name = 'meeting-recording-'.$meeting->public_id.'.'.strtolower((string) $f->file_type === 'M4A' ? 'm4a' : ((string) $f->file_type === 'MP4' ? 'mp4' : 'txt'));
        $headers = $opened['headers'] + ['Content-Type' => 'application/octet-stream'];
        $headers['Content-Disposition'] = $disposition.'; filename="'.$name.'"';
        $headers['Cache-Control'] = 'no-store, private';
        $headers['X-Content-Type-Options'] = 'nosniff';

        return response()->stream(function () use ($opened) {
            $body = $opened['body'];
            while (! $body->eof()) {
                echo $body->read(1024 * 256);
                flush();
            }
        }, $opened['status'], $headers);
    }

    /** What this person may know. The provider sees everything about the recording; the student only what was shared. */
    private function present(ZoomMeeting $m, int $userId): array
    {
        $provider = $m->provider_id === $userId;
        $visible = $m->recordingVisibleTo($userId);
        $out = [
            'meeting_id' => $m->public_id,
            'enabled' => ZoomRecordingService::enabled(),
            'consent' => $m->recording_consent,
            'status' => $provider || $m->recording_consent !== 'none' ? $m->recording_status : 'none',
            'shared' => $m->recordingShared(),
            'files' => $visible ? $m->recordings()->where('status', 'available')->orderBy('id')->get()->map(fn ($f) => [
                'id' => $f->id, 'type' => $f->file_type, 'kind' => $f->recording_type, 'size' => $f->file_size, 'media' => $f->isMedia(), 'recorded_at' => $f->recorded_at?->toIso8601String(),
            ])->values() : [],
        ];
        if ($provider) {
            $out['external_share_warning'] = (bool) $m->recording_external_share;
            $out['shared_at'] = $m->recording_shared_at?->toIso8601String();
            $out['revoked_at'] = $m->recording_revoked_at?->toIso8601String();
        }

        return $out;
    }

    private function meeting(Request $request, string $publicId): ZoomMeeting
    {
        $m = ZoomMeeting::where('public_id', $publicId)->firstOrFail();
        abort_unless($m->includes($request->user()->id), 403);

        return $m;
    }
}
