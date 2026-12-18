<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\MaterialShare;
use App\Models\PeerConversation;
use App\Models\PeerMessage;
use App\Models\Summary;
use App\Models\User;
use App\Models\UserBlock;
use App\Services\NotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * STUDENT-M-5: share a summary with another student by @username.
 *
 * Open decision Q4 (own copy vs view-only, subscribers only): this build is VIEW-ONLY
 * and revocable, with no subscriber restriction. The recipient never gets a copy and
 * cannot edit; the owner can revoke at any time. Sharing with someone who has not
 * accepted a conversation follows the message-request rules: the share stays `pending`
 * (and a request carrying a card is sent) until the recipient accepts.
 */
class MaterialShareController extends Controller
{
    private function ownedSummary(Request $request, int $id): Summary
    {
        $s = Summary::with('lecture')->findOrFail($id);
        abort_unless($s->lecture && $s->lecture->user_id === $request->user()->id, 404);

        return $s;
    }

    public function store(Request $request, NotificationService $notify): JsonResponse
    {
        $me = $request->user();
        $data = $request->validate([
            'username' => ['required', 'string', 'max:30'],
            'item_type' => ['required', 'in:summary'],
            'item_id' => ['required', 'integer'],
        ]);
        $summary = $this->ownedSummary($request, (int) $data['item_id']);

        $to = User::where('username_lower', Str::lower(trim($data['username'])))->where('status', 'active')->first();
        if (! $to || $to->id === $me->id || $to->role !== 'student') {
            return response()->json(['message' => 'Not found'], 404);
        }
        if (UserBlock::between($me->id, $to->id) || ! $to->accept_message_requests) {
            // Same silent answer as a pending share: the sender is not told about blocks.
            return response()->json(['data' => ['status' => 'pending']], 202);
        }

        $conv = PeerConversation::where(fn ($q) => $q->where('initiator_id', $me->id)->where('recipient_id', $to->id))
            ->orWhere(fn ($q) => $q->where('initiator_id', $to->id)->where('recipient_id', $me->id))->first();
        $accepted = $conv && $conv->status === 'accepted';

        $share = MaterialShare::updateOrCreate(
            ['owner_id' => $me->id, 'recipient_id' => $to->id, 'item_type' => 'summary', 'item_id' => $summary->id],
            ['status' => $accepted ? 'active' : 'pending'],
        );

        if (! $conv) {
            $conv = PeerConversation::create([
                'initiator_id' => $me->id, 'recipient_id' => $to->id, 'status' => 'pending',
                'source_type' => 'username', 'last_message_at' => now(),
            ]);
            $notify->create($to, 'peer.request', 'New message request', 'A student sent you a message request.', '/messages?box=requests', ['peer_conversation_id' => $conv->id], $me, false);
        } elseif ($conv->status === 'declined' || $conv->status === 'blocked') {
            return response()->json(['data' => ['status' => 'pending']], 202); // silent
        }
        if ($conv->status === 'pending' && $conv->initiator_id !== $me->id) {
            return response()->json(['data' => ['status' => 'pending']], 202);
        }
        PeerMessage::create(['peer_conversation_id' => $conv->id, 'sender_id' => $me->id, 'card_type' => 'summary', 'card_id' => $share->id]);
        $conv->forceFill(['last_message_at' => now()])->save();
        if ($accepted) {
            $notify->create($to, 'share.received', 'A summary was shared with you', $summary->title, '/shared', ['share_id' => $share->id], $me, false);
        }

        return response()->json(['data' => ['id' => $share->id, 'status' => $share->status]], 201);
    }

    /** Called when a request is accepted: activate shares that were waiting for it. */
    public static function activatePending(int $ownerId, int $recipientId): void
    {
        $shares = MaterialShare::where('owner_id', $ownerId)->where('recipient_id', $recipientId)->where('status', 'pending')->get();
        foreach ($shares as $s) {
            $s->forceFill(['status' => 'active'])->save();
            app(NotificationService::class)->create($recipientId, 'share.received', 'A summary was shared with you', null, '/shared', ['share_id' => $s->id], $ownerId, false);
        }
    }

    public function received(Request $request): JsonResponse
    {
        $rows = MaterialShare::where('recipient_id', $request->user()->id)->where('status', 'active')->latest()->get();
        $summaries = Summary::with('lecture')->whereIn('id', $rows->pluck('item_id'))->get()->keyBy('id');
        $owners = User::whereIn('id', $rows->pluck('owner_id'))->get(['id', 'name', 'username'])->keyBy('id');

        return response()->json(['data' => $rows->filter(fn ($r) => $summaries->has($r->item_id))->map(fn ($r) => [
            'id' => $r->id,
            'item_type' => $r->item_type,
            'title' => $summaries[$r->item_id]->title,
            'owner' => ['name' => $owners[$r->owner_id]->name ?? null, 'username' => $owners[$r->owner_id]->username ?? null],
            'shared_at' => $r->created_at,
        ])->values()->all()]);
    }

    public function showReceived(Request $request, int $id): JsonResponse
    {
        $share = MaterialShare::where('id', $id)->where('recipient_id', $request->user()->id)->where('status', 'active')->firstOrFail();
        $s = Summary::findOrFail($share->item_id);

        return response()->json(['data' => [
            'id' => $share->id,
            'read_only' => true,
            'title' => $s->title,
            'language' => $s->language,
            'content_html' => $s->content_html,
            'content_markdown' => $s->content_markdown,
        ]]);
    }

    public function sent(Request $request): JsonResponse
    {
        $rows = MaterialShare::where('owner_id', $request->user()->id)->where('status', '!=', 'revoked')->latest()->get();

        return response()->json(['data' => $rows->map(fn ($r) => ['id' => $r->id, 'item_id' => $r->item_id, 'status' => $r->status])->all()]);
    }

    public function revoke(Request $request, int $id): JsonResponse
    {
        $share = MaterialShare::where('id', $id)->where('owner_id', $request->user()->id)->firstOrFail();
        $share->forceFill(['status' => 'revoked'])->save();

        return response()->json(['message' => 'Revoked']);
    }
}
