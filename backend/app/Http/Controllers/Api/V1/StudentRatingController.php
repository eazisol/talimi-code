<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\MentorSession;
use App\Models\StudentRating;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Provider -> student rating for a completed session.
 *
 * Client decision (2026-12-01): these ratings are visible ONLY to authorized providers and to administrators. A student never
 * sees them, and neither does the public. "Authorized provider" = the rating provider, or another provider who has (or had) a
 * session with that student. Enforced here on the server.
 */
class StudentRatingController extends Controller
{
    public function show(Request $request, int $sessionId): JsonResponse
    {
        $session = $this->sessionFor($request, $sessionId);
        $rating = StudentRating::where('mentor_session_id', $session->id)->first();
        $isProvider = $session->mentor_id === $request->user()->id;
        if (! $isProvider) {
            $rating = null; // the student (the only other participant) never sees it
        }

        return response()->json(['data' => $rating ? $this->shape($rating, $isProvider) : null]);
    }

    public function store(Request $request, int $sessionId): JsonResponse
    {
        $session = $this->sessionFor($request, $sessionId);
        abort_unless($session->mentor_id === $request->user()->id, 403);

        $data = $request->validate([
            'rating' => ['required', 'integer', 'min:1', 'max:5'],
            'comment' => ['nullable', 'string', 'max:2000'],
        ]);
        if ($session->status !== 'completed') {
            throw ValidationException::withMessages(['session' => 'You can only rate a student after a completed session.']);
        }

        $rating = StudentRating::firstOrNew(['mentor_session_id' => $session->id]);
        $created = ! $rating->exists;
        $rating->fill([
            'provider_user_id' => $session->mentor_id,
            'student_id' => $session->student_id,
            'rating' => $data['rating'],
            'comment' => $data['comment'] ?? null,
        ]);
        $rating->save(); // status is never reset here: an admin-archived rating stays archived

        return response()->json(['data' => $this->shape($rating, true)], $created ? 201 : 200);
    }

    /**
     * Ratings other providers gave a student, for a provider who has (or had) a session with that student.
     * Rating providers' identities stay hidden; only `mine` marks the caller's own rating.
     */
    public function forStudent(Request $request, int $studentId): JsonResponse
    {
        $me = $request->user();
        $related = MentorSession::query()->where('mentor_id', $me->id)->where('student_id', $studentId)
            ->whereIn('status', ['pending', 'upcoming', 'completed'])->exists();
        abort_unless($related, 404); // not authorized: same answer as an unknown student

        $rows = StudentRating::query()->where('student_id', $studentId)->where('status', 'published')->latest('id')->limit(100)->get();
        $count = $rows->count();

        return response()->json(['data' => [
            'count' => $count,
            'average' => $count ? round($rows->avg('rating'), 2) : null,
            'ratings' => $rows->map(fn (StudentRating $r) => [
                'id' => $r->id, 'rating' => $r->rating, 'comment' => $r->comment,
                'mine' => $r->provider_user_id === $me->id, 'created_at' => $r->created_at?->toIso8601String(),
            ])->values(),
        ]]);
    }

    /** Participants only; anyone else gets the same 404 as a missing id. */
    private function sessionFor(Request $request, int $sessionId): MentorSession
    {
        $session = MentorSession::find($sessionId);
        abort_if($session === null, 404);
        abort_unless(in_array($request->user()->id, [$session->student_id, $session->mentor_id], true), 404);

        return $session;
    }

    private function shape(StudentRating $r, bool $provider): array
    {
        return [
            'id' => $r->id,
            'session_id' => $r->mentor_session_id,
            'rating' => $r->rating,
            'comment' => $r->comment,
            'status' => $provider ? $r->status : null,
            'created_at' => $r->created_at?->toIso8601String(),
        ];
    }
}
