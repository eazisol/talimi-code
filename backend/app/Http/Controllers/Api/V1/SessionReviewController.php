<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\SessionReviewResource;
use App\Models\MentorProfile;
use App\Models\MentorSession;
use App\Models\SessionReview;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class SessionReviewController extends Controller
{
    /** Public reviews for a mentor, or the mentor's own inbox when ?mine=1. */
    public function index(Request $request): JsonResponse
    {
        $query = SessionReview::query()->with(['student', 'mentorProfile'])->latest();

        if ($request->boolean('mine')) {
            $profile = MentorProfile::where('user_id', $request->user()?->id)->firstOrFail();
            $query->where('mentor_profile_id', $profile->id);
        } elseif ($slug = $request->query('mentor')) {
            // Same visibility rule as the public profile: unlisted/unapproved providers expose no reviews.
            $profile = MentorProfile::where('slug', $slug)->publiclyVisible()->firstOrFail();
            $query->where('mentor_profile_id', $profile->id)->where('status', 'published');
        } else {
            // No slug: only published reviews of publicly visible providers.
            $query->where('status', 'published')
                ->whereHas('mentorProfile', fn ($p) => $p->publiclyVisible());
        }

        return response()->json(['data' => SessionReviewResource::collection($query->limit(100)->get())]);
    }

    /** Published reviews of a publicly visible mentor; open to guests (the public profile page). */
    public function forMentor(string $slug): JsonResponse
    {
        $profile = MentorProfile::query()->where('slug', $slug)->publiclyVisible()->firstOrFail();
        $rows = SessionReview::query()->with(['student', 'mentorProfile'])
            ->where('mentor_profile_id', $profile->id)->where('status', 'published')
            ->latest()->limit(100)->get();

        return response()->json(['data' => SessionReviewResource::collection($rows)]);
    }

    /** Student leaves a review for a completed session. */
    public function store(Request $request, int $sessionId): JsonResponse
    {
        // Non-participants get the same 404 as a missing id so session ids cannot be probed.
        $session = MentorSession::find($sessionId);
        abort_if($session === null, 404);
        $uid = $request->user()->id;
        abort_unless(in_array($uid, [$session->student_id, $session->mentor_id], true), 404);
        abort_unless($session->student_id === $uid, 403);

        $data = $request->validate([
            'rating' => ['required', 'integer', 'min:1', 'max:5'],
            'recommend' => ['nullable', 'boolean'],
            'comment' => ['nullable', 'string', 'max:2000'],
            'tags' => ['nullable', 'array', 'max:8'],
            'tags.*' => ['string', 'max:40'],
        ]);

        if ($session->status !== 'completed') {
            throw ValidationException::withMessages(['session' => 'You can only review a completed session.']);
        }

        // One review per session. Re-submitting edits it, but never undoes moderation:
        // a review the mentor/admin archived or flagged keeps that status.
        $review = SessionReview::firstOrNew(['mentor_session_id' => $session->id]);
        $review->fill([
            'mentor_profile_id' => $session->mentor_profile_id,
            'student_id' => $session->student_id,
            'rating' => $data['rating'],
            'recommend' => $data['recommend'] ?? ($data['rating'] >= 4),
            'comment' => $data['comment'] ?? null,
            'tags' => $data['tags'] ?? [],
        ]);
        $review->status = $review->exists ? $review->status : 'published';
        $created = ! $review->exists;
        $review->save();

        $this->recalculate($session->mentor_profile_id);

        return response()->json(['data' => new SessionReviewResource($review->load(['student', 'mentorProfile']))], $created ? 201 : 200);
    }

    /** Mentor reports a review; only admin publishes / archives / clears flags. */
    public function update(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['status' => ['required', 'in:published,archived,flagged']]);

        $review = SessionReview::with('mentorProfile')->findOrFail($id);
        $user = $request->user();
        $isAdmin = $user->role === 'admin';
        $isReviewedMentor = $review->mentorProfile?->user_id === $user->id;
        abort_unless($isAdmin || $isReviewedMentor, 403);

        // Reviewed mentors may only flag (report). Publishing, archiving, or clearing a
        // flag would undo moderation and is admin-only.
        if (! $isAdmin && $data['status'] !== 'flagged') {
            throw ValidationException::withMessages([
                'status' => 'You can only report a review. An admin must publish or archive it.',
            ]);
        }

        // A provider may not report a review again after an administrator has ruled on it.
        if (! $isAdmin && $review->admin_reviewed_at !== null) {
            throw ValidationException::withMessages([
                'status' => 'This review was already reviewed by Talimi and cannot be reported again.',
            ]);
        }

        $update = ['status' => $data['status']];
        // An admin moving a reported review back to published (or archiving it) is the ruling.
        if ($isAdmin && $review->status === 'flagged' && $data['status'] !== 'flagged') {
            $update['admin_reviewed_at'] = now();
        }
        $review->update($update);
        $this->recalculate($review->mentor_profile_id);

        return response()->json(['data' => new SessionReviewResource($review->fresh()->load(['student', 'mentorProfile']))]);
    }

    /**
     * C-2: rate a Zoom meeting that was started from chat WITHOUT a booking. Off unless an administrator enables it. Server-verified:
     * only the student of the meeting, only when the meeting is completed (set by Zoom's own webhook, never by the browser), only once.
     */
    public function storeForMeeting(Request $request, string $meeting): JsonResponse
    {
        abort_unless(config('platform.rate_chat_meetings'), 403, 'Ratings for chat meetings are not enabled.');
        $m = \App\Models\ZoomMeeting::where('public_id', $meeting)->firstOrFail();
        abort_unless($m->includes($request->user()->id), 404);
        abort_unless($m->student_id === $request->user()->id, 403);
        if ($m->mentor_session_id !== null) {
            throw ValidationException::withMessages(['meeting' => 'This meeting belongs to a booked session: rate the session instead.']);
        }
        if ($m->status !== 'completed') {
            throw ValidationException::withMessages(['meeting' => 'You can only rate a completed meeting.']);
        }
        $data = $request->validate([
            'rating' => ['required', 'integer', 'min:1', 'max:5'],
            'recommend' => ['nullable', 'boolean'],
            'comment' => ['nullable', 'string', 'max:2000'],
            'tags' => ['nullable', 'array', 'max:8'],
            'tags.*' => ['string', 'max:40'],
        ]);
        $profile = MentorProfile::where('user_id', $m->provider_id)->firstOrFail();
        $existing = SessionReview::where('zoom_meeting_id', $m->id)->first();
        if ($existing) {
            throw ValidationException::withMessages(['meeting' => 'This meeting has already been rated.']); // duplicate protection
        }
        $review = SessionReview::create([
            'zoom_meeting_id' => $m->id, 'mentor_profile_id' => $profile->id, 'student_id' => $m->student_id, 'rating' => $data['rating'],
            'recommend' => $data['recommend'] ?? ($data['rating'] >= 4), 'comment' => $data['comment'] ?? null, 'tags' => $data['tags'] ?? [], 'status' => 'published',
        ]);
        $this->recalculate($profile->id);

        return response()->json(['data' => new SessionReviewResource($review->load(['student', 'mentorProfile']))], 201);
    }

    private function recalculate(int $profileId): void
    {
        $rows = SessionReview::where('mentor_profile_id', $profileId)->where('status', 'published');
        MentorProfile::whereKey($profileId)->update([
            'rating_avg' => round((float) $rows->avg('rating'), 2),
            'rating_count' => (clone $rows)->count(),
        ]);
    }
}
