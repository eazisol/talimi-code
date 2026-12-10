<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\WhatsAppAttachment;
use App\Models\WhatsAppGroup;
use App\Models\WhatsAppGroupMember;
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppSummaryRun;
use App\Services\WhatsAppSummaryService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Student side of the WhatsApp module. A student sees a group, its attachments and its summaries ONLY while an
 * admin has granted them an active membership of an approved, active group. Nothing is inferred (no phone
 * matching, no course guessing). Raw messages are never returned: only generated summaries and attachments.
 *
 *   GET  /student/whatsapp/groups
 *   GET  /student/whatsapp/summaries            history
 *   POST /student/whatsapp/summaries            {group_id, from, to}
 *   GET  /student/whatsapp/summaries/{id}
 *   POST /student/whatsapp/summaries/{id}/retry
 *   GET  /student/whatsapp/groups/{id}/attachments
 *   POST /student/whatsapp/attachments/{id}/link    -> short-lived signed download URL
 *   GET  /student/whatsapp/attachments/{id}/file    (signed)
 */
class StudentWhatsAppController extends Controller
{
    public function __construct(private readonly WhatsAppSummaryService $summaries)
    {
    }

    public function groups(Request $request): JsonResponse
    {
        $enabled = (bool) config('services.whatsapp.enabled', false);
        if (! $enabled) {
            return response()->json(['data' => [], 'enabled' => false]);
        }

        $groupIds = WhatsAppGroupMember::where('user_id', $request->user()->id)->where('status', 'active')->pluck('whatsapp_group_id');
        $groups = WhatsAppGroup::whereIn('id', $groupIds)->where('admin_approved', true)->where('active', true)
            ->withCount(['messages as messages_count'])->orderBy('name')->get()
            ->map(function (WhatsAppGroup $g) {
                $range = WhatsAppMessage::where('whatsapp_group_id', $g->id)->selectRaw('min(sent_at) as first_at, max(sent_at) as last_at')->first();

                return [
                    'id' => $g->id, 'name' => $g->name, 'member_count' => $g->member_count, 'messages_count' => $g->messages_count,
                    'first_message_at' => $range?->first_at ? Carbon::parse($range->first_at)->toIso8601String() : null,
                    'last_message_at' => $range?->last_at ? Carbon::parse($range->last_at)->toIso8601String() : null,
                    'attachments_count' => WhatsAppAttachment::where('download_status', 'downloaded')
                        ->whereHas('message', fn ($q) => $q->where('whatsapp_group_id', $g->id))->count(),
                ];
            });

        return response()->json(['data' => $groups, 'enabled' => true, 'max_days' => WhatsAppSummaryService::maxDays()]);
    }

    public function requestSummary(Request $request): JsonResponse
    {
        if (! config('services.whatsapp.enabled', false)) {
            return response()->json(['message' => 'WhatsApp summaries are not live yet.', 'code' => 'WHATSAPP_DISABLED'], 503);
        }
        $data = $request->validate([
            'group_id' => ['required', 'integer'],
            'from' => ['required', 'date'],
            'to' => ['required', 'date', 'after_or_equal:from'],
        ]);

        $group = $this->summaries->accessibleGroup($request->user(), (int) $data['group_id']);
        if (! $group) {
            return response()->json(['message' => 'Group not found or access denied.'], 403);
        }
        $from = Carbon::parse($data['from'])->startOfDay();
        $to = Carbon::parse($data['to'])->endOfDay();
        if ($from->copy()->startOfDay()->diffInDays($to->copy()->startOfDay()) > WhatsAppSummaryService::maxDays()) {
            return response()->json(['message' => 'The date range must not exceed '.WhatsAppSummaryService::maxDays().' days.'], 422);
        }
        if ($to->isFuture() && $from->isFuture()) {
            return response()->json(['message' => 'Choose a range that has already started.'], 422);
        }

        // The same quota as every other generated summary (free plan limits apply).
        try {
            app(\App\Services\LectureIntake::class)->assertHasQuota($request->user());
        } catch (\Illuminate\Validation\ValidationException $e) {
            throw $e;
        }

        $run = $this->summaries->request($request->user(), $group, $from, $to);

        return response()->json(['data' => $this->runView($run)], $run->wasRecentlyCreated ? 202 : 200);
    }

    public function history(Request $request): JsonResponse
    {
        $runs = WhatsAppSummaryRun::with('group:id,name')->where('user_id', $request->user()->id)->orderByDesc('id')->limit(50)->get()
            ->map(fn (WhatsAppSummaryRun $r) => $this->runView($this->summaries->sync($r)));

        return response()->json(['data' => $runs]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        $run = WhatsAppSummaryRun::with('group:id,name')->where('user_id', $request->user()->id)->findOrFail($id);

        return response()->json(['data' => $this->runView($this->summaries->sync($run))]);
    }

    public function retry(Request $request, int $id): JsonResponse
    {
        $run = WhatsAppSummaryRun::where('user_id', $request->user()->id)->findOrFail($id);
        if ($run->status !== 'failed') {
            return response()->json(['message' => 'Only a failed summary can be retried.'], 422);
        }
        if (! $this->summaries->accessibleGroup($request->user(), $run->whatsapp_group_id)) {
            return response()->json(['message' => 'Group not found or access denied.'], 403);
        }
        $run->update(['status' => 'queued', 'error_code' => null, 'error_message' => null, 'lecture_id' => null]);
        \App\Jobs\GenerateWhatsAppSummaryJob::dispatch($run->id);

        return response()->json(['data' => $this->runView($run->fresh('group'))], 202);
    }

    public function attachments(Request $request, int $groupId): JsonResponse
    {
        $group = $this->summaries->accessibleGroup($request->user(), $groupId);
        if (! $group) {
            return response()->json(['message' => 'Group not found or access denied.'], 403);
        }
        $rows = WhatsAppAttachment::where('download_status', 'downloaded')
            ->whereHas('message', fn ($q) => $q->where('whatsapp_group_id', $group->id))
            ->with('message:id,sent_at')->orderByDesc('id')->limit(100)->get()
            ->map(fn ($a) => [
                'id' => $a->id, 'filename' => $a->filename, 'mime_type' => $a->mime_type, 'size' => $a->file_size_bytes,
                'sent_at' => $a->message?->sent_at?->toIso8601String(),
            ]);

        return response()->json(['data' => $rows]);
    }

    /** A short-lived signed URL: the file route itself re-checks the membership at download time. */
    public function attachmentLink(Request $request, int $id): JsonResponse
    {
        $attachment = $this->authorizedAttachment($request->user(), $id);
        if (! $attachment) {
            return response()->json(['message' => 'Attachment not found or access denied.'], 403);
        }

        return response()->json(['download_url' => URL::temporarySignedRoute('whatsapp.attachment.file', now()->addMinutes(5), ['id' => $attachment->id, 'user' => $request->user()->id])]);
    }

    public function attachmentFile(Request $request, int $id): StreamedResponse|JsonResponse
    {
        $user = User::find((int) $request->query('user'));
        $attachment = $user ? $this->authorizedAttachment($user, $id) : null;
        if (! $attachment || ! $attachment->storage_path || ! Storage::disk('private')->exists($attachment->storage_path)) {
            return response()->json(['message' => 'Attachment not found or access denied.'], 404);
        }
        $name = $attachment->filename ?: 'attachment.'.pathinfo($attachment->storage_path, PATHINFO_EXTENSION);

        return Storage::disk('private')->download($attachment->storage_path, $name, [
            'Content-Type' => $attachment->mime_type ?: 'application/octet-stream',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    private function authorizedAttachment(User $user, int $id): ?WhatsAppAttachment
    {
        $attachment = WhatsAppAttachment::with('message')->where('download_status', 'downloaded')->find($id);
        $groupId = $attachment?->message?->whatsapp_group_id;

        return $groupId && $this->summaries->accessibleGroup($user, $groupId) ? $attachment : null;
    }

    /** @return array<string, mixed> */
    private function runView(WhatsAppSummaryRun $r): array
    {
        return [
            'id' => $r->id, 'group_id' => $r->whatsapp_group_id, 'group_name' => $r->group?->name,
            'from' => $r->from_date?->toDateString(), 'to' => $r->to_date?->toDateString(),
            'status' => $r->status, 'message_count' => $r->message_count, 'summary_id' => $r->summary_id,
            'error_code' => $r->error_code, 'error_message' => $r->error_message,
            'created_at' => $r->created_at?->toIso8601String(),
        ];
    }
}
