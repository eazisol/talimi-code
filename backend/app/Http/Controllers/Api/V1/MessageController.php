<?php

namespace App\Http\Controllers\Api\V1;

use App\Events\ConversationMessageSent;
use App\Http\Controllers\Controller;
use App\Http\Resources\ConversationMessageResource;
use App\Http\Resources\ConversationResource;
use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Models\MentorProfile;
use App\Models\MentorSession;
use App\Models\User;
use App\Services\NotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MessageController extends Controller
{
    public function __construct(private readonly NotificationService $notifications)
    {
    }

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();

        $conversations = Conversation::query()
            ->with(['student', 'mentor', 'mentorProfile', 'messages' => fn ($q) => $q->latest('id')->limit(1)])
            ->where(fn ($q) => $q->where('student_id', $user->id)->orWhere('mentor_id', $user->id))
            ->orderByDesc('last_message_at')
            ->orderByDesc('id')
            ->get();

        $unread = ConversationMessage::query()
            ->whereIn('conversation_id', $conversations->pluck('id'))
            ->whereNull('read_at')
            ->where('sender_id', '!=', $user->id)
            ->selectRaw('conversation_id, count(*) as total')
            ->groupBy('conversation_id')
            ->pluck('total', 'conversation_id');

        $conversations->each(function ($c) use ($unread) {
            $c->unread_count = (int) ($unread[$c->id] ?? 0);
            $c->setRelation('messages', $c->messages->reverse()->values());
        });

        return response()->json(['data' => ConversationResource::collection($conversations)]);
    }

    /** Start (or reuse) a conversation with a mentor or a student. */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'mentor' => ['nullable', 'string'],       // mentor profile slug
            'user_id' => ['nullable', 'integer'],     // counterpart user id
            'subject' => ['nullable', 'string', 'max:160'],
            'body' => ['nullable', 'string', 'max:5000'],
        ]);

        $user = $request->user();
        $profile = null;

        if (! empty($data['mentor'])) {
            // Same visibility rule as the public profile: hidden providers cannot be contacted by slug.
            $profile = MentorProfile::where('slug', $data['mentor'])->publiclyVisible()->firstOrFail();
            $mentorId = $profile->user_id;
            $studentId = $user->id;
        } else {
            $other = User::findOrFail($data['user_id'] ?? 0);
            $mentorId = $user->role === 'mentor' ? $user->id : $other->id;
            $studentId = $user->role === 'mentor' ? $other->id : $user->id;
            $profile = MentorProfile::where('user_id', $mentorId)->first();
        }

        abort_if($mentorId === $studentId, 422, 'Cannot message yourself.');

        // Client decision 2026-11-27 (#34): a student may write directly to any eligible provider, no booking needed; a provider
        // may only continue with students they already share a conversation or session with; nobody else may start a thread.
        abort_unless(in_array($user->role, ['student', 'mentor'], true), 403, 'You cannot start a conversation with this user.');
        $this->assertMayStartConversation($user, $studentId, $mentorId, $profile);
        $conversation = Conversation::firstOrCreate(
            ['student_id' => $studentId, 'mentor_id' => $mentorId],
            ['mentor_profile_id' => $profile?->id, 'subject' => $data['subject'] ?? null]
        );

        if (! empty($data['body'])) {
            $this->broadcastMessage($this->append($conversation, $user->id, $data['body']));
        }

        return response()->json([
            'data' => new ConversationResource($conversation->fresh()->load(['student', 'mentor', 'mentorProfile', 'messages'])),
        ], 201);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $conversation = $this->find($request, $id);

        $conversation->messages()
            ->whereNull('read_at')
            ->where('sender_id', '!=', $request->user()->id)
            ->update(['read_at' => now()]);

        // Optional ?limit=N returns only the newest N messages (still oldest-first);
        // ?before_id=X pages further back. Without ?limit the whole thread is returned.
        // Without ?limit the thread is still bounded by the list cap (AUD-P2-003): newest N.
        $limit = $request->query('limit') !== null
            ? min(200, max(1, (int) $request->query('limit')))
            : \App\Support\ListCap::max();
        $query = $conversation->messages()->with(['sender', 'offer', 'meeting']);
        if ($before = (int) $request->query('before_id', 0)) {
            $query->where('id', '<', $before);
        }
        $hasMore = false;
        if ($limit) {
            $messages = $query->orderByDesc('id')->limit($limit + 1)->get();
            $hasMore = $messages->count() > $limit;
            $messages = $messages->take($limit)->reverse()->values();
        } else {
            $messages = $query->orderBy('id')->get();
        }

        return response()->json([
            'data' => [
                'me' => $request->user()->id,
                'conversation' => new ConversationResource($conversation->load(['student', 'mentor', 'mentorProfile'])),
                'messages' => ConversationMessageResource::collection($messages),
                'has_more' => $hasMore,
            ],
        ]);
    }

    /**
     * Native long-poll stream: holds the request open (max ~20s) until new
     * messages arrive in the conversation, then returns them.
     */
    public function poll(Request $request, int $id): JsonResponse
    {
        $conversation = $this->find($request, $id);
        $afterId = (int) $request->query('after_id', 0);
        $userId = $request->user()->id;
        // ?timeout=N seconds (0-20) lets callers and tests poll without waiting; the default is
        // MESSAGING_POLL_TIMEOUT (20) and a caller can never hold the request longer than that.
        $hold = min(20, max(0, (int) config('services.messaging.poll_timeout', 20)));
        $deadline = microtime(true) + min($hold, max(0, (int) $request->query('timeout', $hold)));

        do {
            $messages = $conversation->messages()
                ->with(['sender', 'offer', 'meeting'])
                ->where('id', '>', $afterId)
                ->orderBy('id')
                ->get();

            if ($messages->isNotEmpty()) {
                break;
            }

            if (microtime(true) >= $deadline) {
                break;
            }

            usleep(1_000_000);
        } while (true);

        if ($messages->isNotEmpty()) {
            $conversation->messages()
                ->whereNull('read_at')
                ->where('sender_id', '!=', $userId)
                ->update(['read_at' => now()]);
        }

        return response()->json([
            'data' => [
                'me' => $userId,
                'messages' => ConversationMessageResource::collection($messages),
            ],
        ]);
    }

    public function send(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['body' => ['required', 'string', 'max:5000']]);
        $conversation = $this->find($request, $id);
        $this->assertCounterpartAvailable($request->user(), $conversation);
        $message = $this->append($conversation, $request->user()->id, $data['body']);
        $broadcasted = $this->broadcastMessage($message);

        // Message is persisted either way; clients fall back to long-poll when broadcast fails.
        $payload = (new ConversationMessageResource($message->load('sender')))->resolve();
        $payload['broadcasted'] = $broadcasted;

        return response()->json(['data' => $payload], 201);
    }

    /**
     * Who may open a NEW conversation: a student may write to a provider who is approved, listed, active and on an active
     * provider plan (publicly available), without a booking; a provider may write only to a student they already share a
     * session or conversation with. Existing threads and booking participants are always allowed, as long as the other side
     * is still an active account.
     */
    private function assertMayStartConversation(User $actor, int $studentId, int $mentorId, ?MentorProfile $profile): void
    {
        $counterpartId = $actor->id === $studentId ? $mentorId : $studentId;
        abort_unless(User::whereKey($counterpartId)->where('status', 'active')->exists(), 403, 'This account is no longer available.');

        $known = Conversation::where('student_id', $studentId)->where('mentor_id', $mentorId)->exists()
            || MentorSession::where('student_id', $studentId)->where('mentor_id', $mentorId)->exists();
        if ($known) {
            return;
        }

        $actorIsStudentSide = $actor->id === $studentId;
        $mentorBookable = $profile && $profile->user_id === $mentorId && $profile->isPubliclyVisible();

        if (! $actorIsStudentSide || ! $mentorBookable) {
            abort(403, 'You cannot start a conversation with this user.');
        }
    }

    /** Nobody can write into a thread whose other participant has been deactivated or suspended. */
    private function assertCounterpartAvailable(User $actor, Conversation $conversation): void
    {
        $counterpartId = $conversation->student_id === $actor->id ? $conversation->mentor_id : $conversation->student_id;
        abort_unless(User::whereKey($counterpartId)->where('status', 'active')->exists(), 403, 'This account is no longer available.');
    }

    private function append(Conversation $conversation, int $senderId, string $body): ConversationMessage
    {
        $message = $conversation->messages()->create(['sender_id' => $senderId, 'body' => $body]);
        $conversation->update(['last_message_at' => now()]);
        app(\App\Services\ChatPackageService::class)->recordMessage($message); // no-op until the counting rule is confirmed and a package is active
        $this->notifications->messageReceived($message);

        return $message;
    }

    /** @return bool true when the event was handed to the broadcaster without throwing */
    private function broadcastMessage(ConversationMessage $message): bool
    {
        try {
            broadcast(new ConversationMessageSent($message));

            return true;
        } catch (\Throwable $e) {
            report($e);

            return false;
        }
    }

    private function find(Request $request, int $id): Conversation
    {
        $conversation = Conversation::findOrFail($id);
        abort_unless($conversation->includes($request->user()->id), 403);

        return $conversation;
    }
}
