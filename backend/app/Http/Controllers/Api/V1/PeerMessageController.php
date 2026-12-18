<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\ForumThread;
use App\Models\PeerConversation;
use App\Models\PeerMessage;
use App\Models\PeerReport;
use App\Models\User;
use App\Models\UserBlock;
use App\Services\NotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * STUDENT-M-4: student-to-student messages by request.
 *
 * - The first message is a request: it lands in the recipient's Requests, not the inbox.
 * - Only Accept opens a two-way chat; before that the sender cannot send more.
 * - A decline or a block is never revealed to the sender (they keep seeing "Pending").
 * - Anonymous recipient (request from an anonymous post/comment): the INITIATOR never
 *   receives the author's id, name or username until the author explicitly reveals.
 *   `recipient_anonymous` is set server-side only; a client can never send it.
 * - Provider chats (`conversations`) are untouched.
 */
class PeerMessageController extends Controller
{
    private function isStudent(User $u): bool
    {
        return $u->role === 'student' && $u->status === 'active';
    }

    private function mine(Request $request, int $id): PeerConversation
    {
        $c = PeerConversation::findOrFail($id);
        abort_unless($c->includes($request->user()->id), 404);

        return $c;
    }

    /** The other participant as the viewer is allowed to see them. */
    private function counterpart(PeerConversation $c, int $viewerId): array
    {
        if ($c->hidesOtherFrom($viewerId)) {
            return ['anonymous' => true, 'name' => null, 'username' => null, 'id' => null];
        }
        $o = User::find($c->otherId($viewerId), ['id', 'name', 'username']);

        return ['anonymous' => false, 'name' => $o?->name, 'username' => $o?->username, 'id' => $o?->id];
    }

    private function present(PeerConversation $c, int $viewerId, bool $withMessages = false): array
    {
        $isRecipient = $c->recipient_id === $viewerId;
        // The sender is never told about a decline or a block: they just see "pending".
        $status = (! $isRecipient && in_array($c->status, ['declined', 'blocked'], true)) ? 'pending' : $c->status;
        $last = $c->messages()->latest('id')->first();
        $out = [
            'id' => $c->id,
            'status' => $status,
            'role' => $isRecipient ? 'recipient' : 'initiator',
            'counterpart' => $this->counterpart($c, $viewerId),
            // The anonymous author may reveal; nobody else sees this flag as true.
            'can_reveal' => $c->recipient_anonymous && $isRecipient && $c->identity_revealed_at === null && $c->status === 'accepted',
            'can_send' => $c->status === 'accepted',
            'last_message' => $last ? Str::limit((string) ($last->body ?? ''), 120) : null,
            'last_message_at' => $c->last_message_at,
            'unread' => $c->messages()->where('sender_id', '!=', $viewerId)->whereNull('read_at')->count(),
        ];
        if ($withMessages) {
            $out['messages'] = $c->messages()->orderBy('id')->get()->map(fn (PeerMessage $m) => [
                'id' => $m->id,
                'mine' => $m->sender_id === $viewerId,
                'body' => $m->body,
                'card' => $m->card_type ? ['type' => $m->card_type, 'id' => $m->card_id] : null,
                'created_at' => $m->created_at,
            ])->all();
        }

        return $out;
    }

    public function index(Request $request): JsonResponse
    {
        $uid = $request->user()->id;
        $box = $request->query('box', 'inbox'); // inbox|requests|sent
        $q = PeerConversation::query();
        if ($box === 'requests') {
            $q->where('recipient_id', $uid)->where('status', 'pending');
        } elseif ($box === 'sent') {
            $q->where('initiator_id', $uid)->whereIn('status', ['pending', 'declined', 'blocked']);
        } else {
            $q->where('status', 'accepted')->where(fn ($w) => $w->where('initiator_id', $uid)->orWhere('recipient_id', $uid));
        }
        $rows = $q->orderByDesc('last_message_at')->limit(100)->get();

        return response()->json(['data' => $rows->map(fn ($c) => $this->present($c, $uid))->all()]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $c = $this->mine($request, $id);
        $uid = $request->user()->id;
        PeerMessage::where('peer_conversation_id', $c->id)->where('sender_id', '!=', $uid)->whereNull('read_at')->update(['read_at' => now()]);

        return response()->json(['data' => $this->present($c, $uid, true)]);
    }

    /** Start a request by @username or from a forum post. */
    public function store(Request $request, NotificationService $notify): JsonResponse
    {
        $me = $request->user();
        abort_unless($this->isStudent($me), 403);
        $data = $request->validate([
            'username' => ['nullable', 'string', 'max:30'],
            'forum_thread_id' => ['nullable', 'integer'],
            'body' => ['required', 'string', 'max:2000'],
        ]);
        abort_if(empty($data['username']) && empty($data['forum_thread_id']), 422, 'Recipient required');

        $anonymous = false;
        $sourceType = 'username';
        $sourceId = null;
        if (! empty($data['forum_thread_id'])) {
            $thread = ForumThread::findOrFail($data['forum_thread_id']);
            $recipient = User::findOrFail($thread->user_id);
            $sourceType = 'post';
            $sourceId = $thread->id;
            // Anonymous posts (STUDENT-C-4) will set this column; until then no post is anonymous.
            $anonymous = (bool) ($thread->is_anonymous ?? false);
        } else {
            $recipient = User::where('username_lower', Str::lower(trim($data['username'])))->first();
        }

        // Same answer for "unknown", "self", "not a student", "blocked", "requests off": no enumeration.
        $deliverable = $recipient && $recipient->id !== $me->id && $this->isStudent($recipient)
            && $recipient->accept_message_requests && ! UserBlock::between($me->id, $recipient->id);

        if (! $recipient || $recipient->id === $me->id) {
            return response()->json(['message' => 'Not found'], 404);
        }

        $existing = PeerConversation::where('initiator_id', $me->id)->where('recipient_id', $recipient->id)->first()
            ?? PeerConversation::where('initiator_id', $recipient->id)->where('recipient_id', $me->id)->first();

        if ($existing && $existing->status === 'accepted') {
            return $this->sendInto($existing, $me, $data['body'], $notify);
        }
        if ($existing && $existing->initiator_id === $me->id) {
            // A request already exists (pending/declined/blocked): no second message before acceptance.
            return response()->json(['data' => $this->present($existing, $me->id)], 200);
        }

        if (! $deliverable) {
            // Silent: look exactly like a pending request without storing anything.
            return response()->json(['data' => ['id' => null, 'status' => 'pending', 'role' => 'initiator']], 202);
        }

        $c = PeerConversation::create([
            'initiator_id' => $me->id,
            'recipient_id' => $recipient->id,
            'status' => 'pending',
            'recipient_anonymous' => $anonymous,
            'source_type' => $sourceType,
            'source_id' => $sourceId,
            'last_message_at' => now(),
        ]);
        PeerMessage::create(['peer_conversation_id' => $c->id, 'sender_id' => $me->id, 'body' => $data['body']]);
        $notify->create($recipient, 'peer.request', 'New message request', 'A student sent you a message request.', '/messages?box=requests', ['peer_conversation_id' => $c->id], $me, false);

        return response()->json(['data' => $this->present($c, $me->id)], 201);
    }

    private function sendInto(PeerConversation $c, User $me, string $body, NotificationService $notify): JsonResponse
    {
        $other = $c->otherId($me->id);
        if (UserBlock::between($me->id, $other)) {
            return response()->json(['message' => 'Not found'], 404);
        }
        $m = PeerMessage::create(['peer_conversation_id' => $c->id, 'sender_id' => $me->id, 'body' => $body]);
        $c->forceFill(['last_message_at' => now()])->save();
        // Never leak an anonymous author's name to the other side through the notification.
        $actor = $c->hidesOtherFrom($other) ? null : $me;
        $notify->create($other, 'peer.message', 'New message', 'You have a new message.', '/messages', ['peer_conversation_id' => $c->id], $actor, false);

        return response()->json(['data' => ['id' => $m->id, 'conversation' => $this->present($c, $me->id)]], 201);
    }

    public function send(Request $request, int $id, NotificationService $notify): JsonResponse
    {
        $c = $this->mine($request, $id);
        $data = $request->validate(['body' => ['required', 'string', 'max:2000']]);
        abort_unless($c->status === 'accepted', 403, 'Request not accepted');

        return $this->sendInto($c, $request->user(), $data['body'], $notify);
    }

    private function recipientOnly(Request $request, int $id): PeerConversation
    {
        $c = $this->mine($request, $id);
        abort_unless($c->recipient_id === $request->user()->id, 403);

        return $c;
    }

    public function accept(Request $request, int $id, NotificationService $notify): JsonResponse
    {
        $c = $this->recipientOnly($request, $id);
        abort_unless($c->status === 'pending', 409);
        $c->forceFill(['status' => 'accepted'])->save();
        MaterialShareController::activatePending($c->initiator_id, $c->recipient_id);
        $actor = $c->recipient_anonymous ? null : $request->user();
        $notify->create($c->initiator_id, 'peer.accepted', 'Message request accepted', 'Your message request was accepted.', '/messages', ['peer_conversation_id' => $c->id], $actor, false);

        return response()->json(['data' => $this->present($c, $request->user()->id)]);
    }

    public function decline(Request $request, int $id): JsonResponse
    {
        $c = $this->recipientOnly($request, $id);
        abort_unless($c->status === 'pending', 409);
        $c->forceFill(['status' => 'declined'])->save(); // the sender is not notified

        return response()->json(['data' => ['id' => $c->id, 'status' => 'declined']]);
    }

    public function block(Request $request, int $id): JsonResponse
    {
        $c = $this->recipientOnly($request, $id);
        UserBlock::firstOrCreate(['blocker_id' => $request->user()->id, 'blocked_id' => $c->initiator_id]);
        $c->forceFill(['status' => 'blocked'])->save();

        return response()->json(['data' => ['id' => $c->id, 'status' => 'blocked']]);
    }

    public function report(Request $request, int $id): JsonResponse
    {
        $c = $this->mine($request, $id);
        $data = $request->validate(['reason' => ['nullable', 'string', 'max:500']]);
        PeerReport::create(['peer_conversation_id' => $c->id, 'reporter_id' => $request->user()->id, 'reason' => $data['reason'] ?? null]);

        return response()->json(['message' => 'Reported'], 201);
    }

    /** Only the anonymous author may agree to reveal who they are. */
    public function reveal(Request $request, int $id, NotificationService $notify): JsonResponse
    {
        $c = $this->recipientOnly($request, $id);
        abort_unless($c->recipient_anonymous && $c->status === 'accepted' && $c->identity_revealed_at === null, 409);
        $c->forceFill(['identity_revealed_at' => now()])->save();
        $notify->create($c->initiator_id, 'peer.revealed', 'Identity revealed', 'The author chose to reveal their identity.', '/messages', ['peer_conversation_id' => $c->id], $request->user(), false);

        return response()->json(['data' => $this->present($c, $request->user()->id)]);
    }

    public function blocks(Request $request): JsonResponse
    {
        $rows = UserBlock::where('blocker_id', $request->user()->id)->pluck('blocked_id');
        $users = User::whereIn('id', $rows)->get(['id', 'name', 'username']);

        return response()->json(['data' => $users->map(fn ($u) => ['id' => $u->id, 'name' => $u->name, 'username' => $u->username])->all()]);
    }

    public function unblock(Request $request, int $userId): JsonResponse
    {
        UserBlock::where('blocker_id', $request->user()->id)->where('blocked_id', $userId)->delete();

        return response()->json(['message' => 'Unblocked']);
    }
}
