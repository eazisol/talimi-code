<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\MentorSession;
use App\Models\SessionMaterial;
use App\Services\NotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The provider decides, per meeting and per item, whether the student sees the summary / recording. Server-side enforced. */
class SessionMaterialController extends Controller
{
    private const KINDS = ['summary', 'recording'];

    private function session(Request $request, int $id): MentorSession
    {
        $s = MentorSession::findOrFail($id);
        abort_unless($s->student_id === $request->user()->id || $s->mentor_id === $request->user()->id, 403);

        return $s;
    }

    private function asProvider(Request $request, int $id): MentorSession
    {
        $s = $this->session($request, $id);
        abort_unless($s->mentor_id === $request->user()->id, 403);

        return $s;
    }

    private function present(SessionMaterial $m, bool $provider): array
    {
        $base = ['kind' => $m->kind, 'shared' => $m->isShared(), 'shared_at' => $m->shared_at?->toIso8601String()];
        if ($provider) {
            return $base + ['summary_text' => $m->summary_text, 'recording_url' => $m->recording_url, 'consent_confirmed' => $m->consent_confirmed, 'source' => $m->source, 'revoked_at' => $m->revoked_at?->toIso8601String()];
        }

        return $base + ($m->kind === 'summary' ? ['summary_text' => $m->summary_text] : ['recording_url' => $m->recording_url]);
    }

    /** Provider: everything. Student: only items currently shared with them. */
    public function index(Request $request, int $id): JsonResponse
    {
        $s = $this->session($request, $id);
        $provider = $s->mentor_id === $request->user()->id;
        $rows = SessionMaterial::where('mentor_session_id', $s->id)->get();
        if (! $provider) {
            $rows = $rows->filter->isShared();
        }

        return response()->json(['data' => $rows->map(fn ($m) => $this->present($m, $provider))->values()]);
    }

    public function save(Request $request, int $id, string $kind): JsonResponse
    {
        abort_unless(in_array($kind, self::KINDS, true), 404);
        $s = $this->asProvider($request, $id);
        if ($s->status !== 'completed') {
            return response()->json(['message' => 'Materials can only be added to a completed meeting.', 'code' => 'SESSION_NOT_COMPLETED'], 422);
        }

        $rules = $kind === 'summary'
            ? ['summary_text' => ['required', 'string', 'min:3', 'max:20000']]
            : ['recording_url' => ['required', 'url:https', 'max:500'], 'consent_confirmed' => ['required', 'accepted']];
        $data = $request->validate($rules);

        if ($kind === 'recording') {
            $host = (string) parse_url($data['recording_url'], PHP_URL_HOST);
            if (filter_var($host, FILTER_VALIDATE_IP) || in_array(strtolower($host), ['localhost'], true) || str_ends_with(strtolower($host), '.local')) {
                return response()->json(['message' => 'The recording link must point to a public website.', 'code' => 'RECORDING_URL_INVALID'], 422);
            }
        }

        $m = SessionMaterial::firstOrNew(['mentor_session_id' => $s->id, 'kind' => $kind]);
        $m->fill($data + ['source' => 'manual'])->save();

        return response()->json(['data' => $this->present($m, true)]);
    }

    public function share(Request $request, int $id, string $kind, NotificationService $notifications): JsonResponse
    {
        abort_unless(in_array($kind, self::KINDS, true), 404);
        $s = $this->asProvider($request, $id);
        $m = SessionMaterial::where('mentor_session_id', $s->id)->where('kind', $kind)->first();
        if (! $m) {
            return response()->json(['message' => 'Add the '.$kind.' first.', 'code' => 'MATERIAL_MISSING'], 422);
        }
        if ($kind === 'recording' && ! $m->consent_confirmed) {
            return response()->json(['message' => 'Confirm participant consent before sharing a recording.', 'code' => 'CONSENT_REQUIRED'], 422);
        }
        $wasShared = $m->isShared();
        $m->update(['shared_at' => $wasShared ? $m->shared_at : now(), 'revoked_at' => null]);
        if (! $wasShared) {
            $notifications->create($s->student_id, 'session.material_shared', 'Your provider shared meeting '.$kind, null, '/sessions/'.$s->id, ['session_id' => $s->id, 'kind' => $kind], $request->user());
        }

        return response()->json(['data' => $this->present($m->fresh(), true)]);
    }

    public function revoke(Request $request, int $id, string $kind): JsonResponse
    {
        abort_unless(in_array($kind, self::KINDS, true), 404);
        $s = $this->asProvider($request, $id);
        $m = SessionMaterial::where('mentor_session_id', $s->id)->where('kind', $kind)->firstOrFail();
        $m->update(['revoked_at' => now()]);

        return response()->json(['data' => $this->present($m->fresh(), true)]);
    }
}
