<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\MentorSession;
use App\Models\PlatformFeedback;
use App\Models\StudentRating;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Private feedback and complaints to the administrators.
 *
 *  - Submitting: any signed-in user. Client decision (2026-12-01): "anonymous" means hidden from the other person and the public,
 *    NOT from administrators, so the author is always stored and shown to administrators only. Rows written before this decision
 *    have no author (user_id NULL) and stay that way: nothing tries to reconstruct them. A complaint about another user is only
 *    accepted when the submitter really shared a session with that user.
 *  - Administrators: list, review, resolve, dismiss and see complaint counts per user. Suspension itself stays a manual admin
 *    decision (PUT /admin/users/{id} status=suspended); nothing here suspends anyone automatically.
 */
class PlatformFeedbackController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'message' => ['required', 'string', 'min:5', 'max:3000'],
            'category' => ['nullable', 'in:'.implode(',', PlatformFeedback::CATEGORIES)],
            'anonymous' => ['nullable', 'boolean'],
            'about_user_id' => ['nullable', 'integer', 'exists:users,id'],
        ]);
        $me = $request->user();
        $about = $data['about_user_id'] ?? null;
        $category = $data['category'] ?? ($about ? 'complaint' : 'general');

        if ($about !== null) {
            if ((int) $about === $me->id) {
                throw ValidationException::withMessages(['about_user_id' => 'You cannot file a complaint about yourself.']);
            }
            $shared = MentorSession::query()
                ->where(fn ($q) => $q->where('student_id', $me->id)->where('mentor_id', $about))
                ->orWhere(fn ($q) => $q->where('mentor_id', $me->id)->where('student_id', $about))
                ->exists();
            if (! $shared) {
                throw ValidationException::withMessages(['about_user_id' => 'A complaint needs a shared session with this user.']);
            }
        }

        $row = PlatformFeedback::create([
            'user_id' => $me->id, // identity retained for authorized administrators only
            'anonymous' => true, // = hidden from the other person and the public
            'category' => $category,
            'about_user_id' => $about,
            'message' => $data['message'],
        ]);

        return response()->json(['data' => ['id' => $row->id, 'status' => $row->status]], 201);
    }

    public function index(Request $request): JsonResponse
    {
        $q = PlatformFeedback::query()->with(['about:id,name,role,status', 'author:id,name'])->latest('id');
        if ($s = $request->query('status')) {
            $q->where('status', $s);
        }
        if ($c = $request->query('category')) {
            $q->where('category', $c);
        }
        if ($u = $request->query('about_user_id')) {
            $q->where('about_user_id', (int) $u);
        }

        $rows = $q->limit(200)->get()->map(fn (PlatformFeedback $f) => [
            'id' => $f->id,
            'category' => $f->category,
            'status' => $f->status,
            'anonymous' => $f->anonymous,
            'author' => $f->author ? ['id' => $f->author->id, 'name' => $f->author->name] : null,
            'legacy_without_author' => $f->user_id === null,
            'about' => $f->about ? ['id' => $f->about->id, 'name' => $f->about->name, 'role' => $f->about->role, 'account_status' => $f->about->status] : null,
            'message' => $f->message,
            'admin_note' => $f->admin_note,
            'created_at' => $f->created_at?->toIso8601String(),
        ]);

        return response()->json(['data' => $rows]);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', 'in:'.implode(',', PlatformFeedback::STATUSES)],
            'admin_note' => ['nullable', 'string', 'max:2000'],
        ]);
        $row = PlatformFeedback::findOrFail($id);
        $row->update($data + ['handled_by' => $request->user()->id]);

        return response()->json(['data' => ['id' => $row->id, 'status' => $row->status, 'admin_note' => $row->admin_note]]);
    }

    /** Complaint pressure per user (open complaints + low private ratings): input for a manual admin decision only. */
    public function complaintSummary(): JsonResponse
    {
        $open = PlatformFeedback::query()->whereNotNull('about_user_id')->whereIn('status', ['new', 'reviewed'])
            ->selectRaw('about_user_id, count(*) as complaints')->groupBy('about_user_id')->pluck('complaints', 'about_user_id');
        $low = StudentRating::query()->where('rating', '<=', 2)->where('status', 'published')
            ->selectRaw('student_id, count(*) as low_ratings')->groupBy('student_id')->pluck('low_ratings', 'student_id');

        $ids = $open->keys()->merge($low->keys())->unique()->values();
        $users = User::whereIn('id', $ids)->get(['id', 'name', 'role', 'status'])->keyBy('id');
        $rows = $ids->map(fn ($id) => [
            'user_id' => $id,
            'name' => $users[$id]->name ?? null,
            'role' => $users[$id]->role ?? null,
            'account_status' => $users[$id]->status ?? null,
            'open_complaints' => (int) ($open[$id] ?? 0),
            'low_private_ratings' => (int) ($low[$id] ?? 0),
        ])->sortByDesc(fn ($r) => $r['open_complaints'] + $r['low_private_ratings'])->values();

        return response()->json(['data' => $rows]);
    }

    /** Provider -> student ratings for moderation (admins only). */
    public function studentRatings(): JsonResponse
    {
        $rows = StudentRating::query()->with(['provider:id,name', 'student:id,name'])->latest('id')->limit(200)->get()->map(fn ($r) => [
            'id' => $r->id, 'session_id' => $r->mentor_session_id, 'rating' => $r->rating, 'comment' => $r->comment, 'status' => $r->status,
            'provider' => $r->provider?->name, 'student' => $r->student?->name, 'created_at' => $r->created_at?->toIso8601String(),
        ]);

        return response()->json(['data' => $rows]);
    }

    public function updateStudentRating(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['status' => ['required', 'in:published,archived,flagged']]);
        $r = StudentRating::findOrFail($id);
        $r->update($data);

        return response()->json(['data' => ['id' => $r->id, 'status' => $r->status]]);
    }
}
