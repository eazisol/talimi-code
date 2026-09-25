<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\ForumReply;
use App\Models\ForumReport;
use App\Models\ForumThread;
use App\Services\NotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AdminForumController extends Controller
{
    public function __construct(private readonly NotificationService $notifications) {}

    /** KPIs for the moderation dashboard. */
    public function stats(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        return response()->json([
            'data' => [
                'threads' => ForumThread::count(),
                'replies' => ForumReply::count(),
                'hidden' => ForumThread::where('status', 'hidden')->count(),
                'open_reports' => ForumReport::where('status', 'open')->count(),
            ],
        ]);
    }

    /** Every thread (including hidden ones) with moderation metadata. */
    public function threads(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $search = trim((string) $request->query('q', ''));
        $status = (string) $request->query('status', 'all');

        $threads = ForumThread::query()
            ->with('user')
            ->withCount('replies')
            ->when($search !== '', function ($q) use ($search) {
                $q->where(function ($inner) use ($search) {
                    $inner->where('title', 'like', "%{$search}%")
                        ->orWhere('category', 'like', "%{$search}%")
                        ->orWhereHas('user', fn ($u) => $u->where('name', 'like', "%{$search}%"));
                });
            })
            ->when($status !== 'all' && $status !== '', fn ($q) => $q->where('status', $status))
            ->orderByDesc('pinned')
            ->orderByDesc('updated_at')
            ->limit(200)
            ->get();

        $reported = ForumReport::where('target_type', 'thread')
            ->where('status', 'open')
            ->pluck('target_id')
            ->map(fn ($id) => (int) $id)
            ->flip();

        return response()->json([
            'data' => $threads->map(fn (ForumThread $t) => [
                'id' => $t->id,
                'title' => $t->title,
                'category' => $t->category,
                'author' => $t->user?->name ?? 'Unknown',
                'replies' => (int) $t->replies_count,
                'pinned' => (bool) $t->pinned,
                'status' => $t->status,
                'reported' => $reported->has((int) $t->id),
                'last_activity' => optional($t->updated_at)->diffForHumans(),
                'created_at' => $t->created_at,
            ])->values(),
        ]);
    }

    /** Pin / unpin, hide / publish a thread. */
    public function updateThread(Request $request, int $id): JsonResponse
    {
        $this->authorizeAdmin($request);

        $data = $request->validate([
            'pinned' => ['sometimes', 'boolean'],
            'status' => ['sometimes', 'in:published,hidden'],
        ]);

        $thread = ForumThread::findOrFail($id);
        $thread->update($data);

        return response()->json(['data' => ['id' => $thread->id, 'pinned' => (bool) $thread->pinned, 'status' => $thread->status]]);
    }

    public function destroyThread(Request $request, int $id): JsonResponse
    {
        $this->authorizeAdmin($request);

        ForumThread::findOrFail($id)->delete();

        return response()->json(['data' => ['deleted' => true]]);
    }

    public function destroyReply(Request $request, int $id): JsonResponse
    {
        $this->authorizeAdmin($request);

        ForumReply::findOrFail($id)->delete();

        return response()->json(['data' => ['deleted' => true]]);
    }

    /** Moderation queue. */
    public function reports(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $status = (string) $request->query('status', 'all');

        $reports = ForumReport::query()
            ->with('user')
            ->when($status !== 'all' && $status !== '', fn ($q) => $q->where('status', $status))
            ->latest()
            ->limit(200)
            ->get();

        return response()->json([
            'data' => $reports->map(fn (ForumReport $r) => $this->reportPayload($r))->values(),
        ]);
    }

    private function reportPayload(ForumReport $r): array
    {
        return [
            'id' => $r->id,
            'target_type' => $r->target_type,
            'target_id' => (int) $r->target_id,
            'target_title' => $r->target_title,
            'reason' => $r->reason,
            'note' => $r->note,
            'status' => $r->status,
            'action' => $r->action ?? 'none',
            'reported_by' => $r->user?->name ?? 'Unknown',
            'created_at' => $r->created_at,
        ];
    }

    /**
     * Resolve a report. `action` optionally hides or removes the reported content
     * in the same request so moderators don't need a second round trip; `ban`
     * additionally suspends the content's author. The author (never the
     * reporter) is notified of any hide/delete/ban.
     *
     * Replies have no hidden state, so "hide" on a reply removes it and the
     * report records `delete` as the action actually taken.
     */
    public function updateReport(Request $request, int $id): JsonResponse
    {
        $this->authorizeAdmin($request);

        $data = $request->validate([
            'status' => ['required', 'in:open,reviewed,dismissed'],
            'action' => ['sometimes', 'in:none,hide,delete,ban'],
        ]);

        $report = ForumReport::findOrFail($id);
        $action = $data['action'] ?? 'none';
        $taken = 'none';

        if ($action !== 'none') {
            $target = $report->target_type === 'thread'
                ? ForumThread::with('user')->find($report->target_id)
                : ForumReply::with(['user', 'thread'])->find($report->target_id);

            if ($target) {
                $author = $target->user;
                $title = $target instanceof ForumThread ? $target->title : $target->thread?->title;

                if ($action === 'ban') {
                    abort_if($author && $author->role === 'admin', 422, 'Administrators cannot be banned from a report.');
                    $author?->update(['status' => 'suspended']);
                }

                if ($target instanceof ForumThread) {
                    $action === 'delete' ? $target->delete() : $target->update(['status' => 'hidden']);
                    $taken = $action;
                } else {
                    $target->delete();
                    $taken = $action === 'hide' ? 'delete' : $action;
                }

                if ($author) {
                    $this->notifications->forumModerationAction($author, $taken, $report->target_type, $title, $report->reason);
                }
            }
        }

        $report->update(['status' => $data['status'], 'action' => $taken]);

        return response()->json(['data' => $this->reportPayload($report->fresh('user'))]);
    }

    private function authorizeAdmin(Request $request): void
    {
        abort_unless($request->user()?->role === 'admin', 403, 'Admin access required.');
    }
}
