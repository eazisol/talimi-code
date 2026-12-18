<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\StoreForumReplyRequest;
use App\Http\Requests\StoreForumReportRequest;
use App\Http\Requests\StoreForumThreadRequest;
use App\Http\Requests\UpdateForumThreadRequest;
use App\Http\Resources\ForumReplyResource;
use App\Http\Resources\ForumThreadResource;
use App\Models\ForumReaction;
use App\Models\ForumReply;
use App\Models\ForumReport;
use App\Models\ForumThread;
use App\Services\NotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ForumController extends Controller
{
    public function __construct(private readonly NotificationService $notifications) {}

    private function baseQuery(Request $request)
    {
        $userId = $request->user()->id;

        return ForumThread::query()
            ->with('user.mentorProfile')
            ->where('status', 'published')
            ->withCount([
                'replies',
                'reactions as upvotes_count' => fn ($q) => $q->where('type', 'upvote'),
                'reactions as likes_count' => fn ($q) => $q->where('type', 'like'),
                'reactions as saves_count' => fn ($q) => $q->where('type', 'save'),
                'reactions as viewer_upvoted' => fn ($q) => $q->where('type', 'upvote')->where('user_id', $userId),
                'reactions as viewer_liked' => fn ($q) => $q->where('type', 'like')->where('user_id', $userId),
                'reactions as viewer_saved' => fn ($q) => $q->where('type', 'save')->where('user_id', $userId),
            ]);
    }

    /**
     * Paginated thread list. `sort=latest` (default) orders by creation date;
     * `sort=active` puts the most recently replied-to threads first, then the
     * busiest ones. Pinned threads always lead, so they open page 1.
     */
    public function index(Request $request): JsonResponse
    {
        $category = $request->query('category');
        $search = trim((string) $request->query('q', ''));
        $sort = $request->query('sort') === 'active' ? 'active' : 'latest';
        $perPage = min(50, max(1, (int) $request->query('per_page', 20)));
        $page = max(1, (int) $request->query('page', 1));

        // PROVIDER-C-3 / STUDENT-C-2: `saved=1` lists only the viewer's own saved posts, newest saved first.
        $savedOnly = $request->boolean('saved');
        $savedAt = null;
        if ($savedOnly) {
            $savedAt = ForumReaction::query()
                ->where('type', 'save')
                ->where('user_id', $request->user()->id)
                ->pluck('created_at', 'thread_id');
        }

        $query = $this->baseQuery($request)
            ->withMax('replies', 'created_at')
            ->when($savedOnly, fn ($q) => $q->whereIn('forum_threads.id', $savedAt->keys()->all()))
            ->when($category && $category !== 'all', fn ($q) => $q->where('category', $category))
            ->when($search !== '', function ($q) use ($search) {
                $q->where(function ($inner) use ($search) {
                    $inner->where('title', 'like', "%{$search}%")
                        ->orWhere('body', 'like', "%{$search}%");
                });
            })
            ->when(! $savedOnly, fn ($q) => $q->orderByDesc('pinned'));

        if ($savedOnly) {
            $savedIds = $savedAt->sortDesc()->keys()->all();
            if ($savedIds) {
                // Portable ordering (works on SQLite and MySQL): rank by position in the newest-saved-first list.
                $case = 'CASE forum_threads.id';
                foreach ($savedIds as $rank => $threadId) {
                    $case .= ' WHEN '.(int) $threadId.' THEN '.(int) $rank;
                }
                $query->orderByRaw($case.' END');
            }
        } elseif ($sort === 'active') {
            // Last activity = newest reply, or the thread itself when nobody replied yet.
            $query->orderByRaw(
                'COALESCE((select max(created_at) from forum_replies where forum_replies.thread_id = forum_threads.id), forum_threads.created_at) desc'
            )->orderByDesc('replies_count');
        }

        $threads = $query
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->paginate($perPage, ['*'], 'page', $page);

        return response()->json([
            'data' => ForumThreadResource::collection($threads->items()),
            'current_page' => $threads->currentPage(),
            'last_page' => $threads->lastPage(),
            'per_page' => $threads->perPage(),
            'total' => $threads->total(),
            'sort' => $sort,
        ]);
    }

    public function store(StoreForumThreadRequest $request): JsonResponse
    {
        $thread = ForumThread::create([
            'user_id' => $request->user()->id,
            ...$request->validated(),
        ]);

        $thread = $this->baseQuery($request)->findOrFail($thread->id);

        return response()->json([
            'message' => 'Discussion posted',
            'thread' => new ForumThreadResource($thread),
        ], 201);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $thread = $this->baseQuery($request)
            ->with(['replies' => fn ($q) => $q->with('user.mentorProfile')->oldest()])
            ->findOrFail($id);

        return response()->json([
            'thread' => new ForumThreadResource($thread),
        ]);
    }

    /** Only the author may edit a discussion (moderators hide or delete instead). */
    public function update(UpdateForumThreadRequest $request, int $id): JsonResponse
    {
        $thread = ForumThread::where('status', 'published')->findOrFail($id);
        abort_unless($thread->user_id === $request->user()->id, 403, 'Not allowed.');

        $thread->update($request->validated());

        return response()->json([
            'message' => 'Discussion updated',
            'thread' => new ForumThreadResource($this->baseQuery($request)->findOrFail($thread->id)),
        ]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $thread = ForumThread::findOrFail($id);
        abort_unless($thread->user_id === $request->user()->id || $request->user()->role === 'admin', 403, 'Not allowed.');
        $thread->delete();

        return response()->json(['message' => 'Discussion deleted']);
    }

    public function storeReply(StoreForumReplyRequest $request, int $id): JsonResponse
    {
        $thread = ForumThread::where('status', 'published')->findOrFail($id);

        $reply = $thread->replies()->create([
            'user_id' => $request->user()->id,
            'body' => $request->validated()['body'],
        ]);

        $this->notifications->forumReplied($reply->setRelation('thread', $thread));

        return response()->json([
            'message' => 'Reply posted',
            'reply' => new ForumReplyResource($reply->load('user.mentorProfile')),
        ], 201);
    }

    public function destroyReply(Request $request, int $id): JsonResponse
    {
        $reply = ForumReply::findOrFail($id);
        abort_unless($reply->user_id === $request->user()->id || $request->user()->role === 'admin', 403, 'Not allowed.');
        $reply->delete();

        return response()->json(['message' => 'Reply deleted']);
    }

    public function react(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'type' => ['required', 'in:upvote,like,save'],
        ]);

        $thread = ForumThread::where('status', 'published')->findOrFail($id);

        $existing = ForumReaction::where('thread_id', $thread->id)
            ->where('user_id', $request->user()->id)
            ->where('type', $data['type'])
            ->first();

        if ($existing) {
            $existing->delete();
            $active = false;
        } else {
            ForumReaction::create([
                'thread_id' => $thread->id,
                'user_id' => $request->user()->id,
                'type' => $data['type'],
            ]);
            $active = true;
            $this->notifications->forumReacted($thread, $data['type'], $request->user());
        }

        $count = ForumReaction::where('thread_id', $thread->id)
            ->where('type', $data['type'])
            ->count();

        return response()->json([
            'type' => $data['type'],
            'active' => $active,
            'count' => $count,
        ]);
    }

    public function report(StoreForumReportRequest $request): JsonResponse
    {
        $data = $request->validated();
        $type = $data['target_type'];
        $userId = $request->user()->id;

        if ($type === 'thread') {
            $thread = ForumThread::where('status', 'published')->findOrFail($data['target_id']);
            $data['target_title'] = $data['target_title'] ?? $thread->title;
        } elseif ($type === 'reply') {
            ForumReply::whereHas('thread', fn ($q) => $q->where('status', 'published'))->findOrFail($data['target_id']);
        }

        // Group pages have no numeric id: 0 + the string reference identifies the target.
        $isForum = in_array($type, ['thread', 'reply'], true);
        $data['target_id'] = $isForum ? (int) $data['target_id'] : 0;
        $data['target_ref'] = $isForum ? null : $data['target_ref'];

        $duplicate = ForumReport::where('user_id', $userId)
            ->where('target_type', $type)
            ->where('target_id', $data['target_id'])
            ->where('target_ref', $data['target_ref'])
            ->where('status', 'open')
            ->exists();
        abort_if($duplicate, 422, 'You have already reported this.');

        $report = ForumReport::create(['user_id' => $userId, ...$data]);

        return response()->json([
            'message' => 'Report submitted',
            'report' => [
                'id' => $report->id,
                'status' => $report->status,
            ],
        ], 201);
    }
}
