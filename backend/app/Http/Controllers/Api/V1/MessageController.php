<?php

namespace App\Http\Controllers\Api\V1;

use App\Events\ConversationMessageSent;
use App\Http\Controllers\Controller;
use App\Http\Resources\ConversationMessageResource;
use App\Http\Resources\ConversationResource;
use App\Models\Conversation;
use App\Models\ConversationMessage;
use App\Models\MentorProfile;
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
            ->with(['student', 'mentor', 'mentorProfile', 'messages' => fn ($q) => $q->latest()->limit(1)])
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
            $profile = MentorProfile::where('slug', $data['mentor'])->firstOrFail();
            $mentorId = $profile->user_id;
            $studentId = $user->id;
        } else {
            $other = User::findOrFail($data['user_id'] ?? 0);
            $mentorId = $user->role === 'mentor' ? $user->id : $other->id;
            $studentId = $user->role === 'mentor' ? $other->id : $user->id;
            $profile = MentorProfile::where('user_id', $mentorId)->first();
        }

        abort_if($mentorId === $studentId, 422, 'Cannot message yourself.');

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

        $messages = $conversation->messages()->with('sender')->orderBy('created_at')->get();

        return response()->json([
            'data' => [
                'me' => $request->user()->id,
                'conversation' => new ConversationResource($conversation->load(['student', 'mentor', 'mentorProfile'])),
                'messages' => ConversationMessageResource::collection($messages),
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
        $deadline = microtime(true) + 20;

        do {
            $messages = $conversation->messages()
                ->with('sender')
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
        $message = $this->append($conversation, $request->user()->id, $data['body']);
        $this->broadcastMessage($message);

        return response()->json(['data' => new ConversationMessageResource($message->load('sender'))], 201);
    }

    private function append(Conversation $conversation, int $senderId, string $body): ConversationMessage
    {
        $message = $conversation->messages()->create(['sender_id' => $senderId, 'body' => $body]);
        $conversation->update(['last_message_at' => now()]);
        $this->notifications->messageReceived($message);

        return $message;
    }

    private function broadcastMessage(ConversationMessage $message): void
    {
        try {
            broadcast(new ConversationMessageSent($message));
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private function find(Request $request, int $id): Conversation
    {
        $conversation = Conversation::findOrFail($id);
        abort_unless($conversation->includes($request->user()->id), 403);

        return $conversation;
    }
}
