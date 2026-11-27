<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Integrations\Security\Redactor;
use App\Jobs\DownloadWhatsAppAttachmentJob;
use App\Jobs\GenerateWhatsAppSummaryJob;
use App\Jobs\SyncWhatsAppMessagesJob;
use App\Models\Course;
use App\Models\GroupCourseApproval;
use App\Models\User;
use App\Models\WhatsAppAttachment;
use App\Models\WhatsAppAuditLog;
use App\Models\WhatsAppGroup;
use App\Models\WhatsAppGroupMember;
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppSummaryRun;
use App\Services\GreenApiClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Admin side of the WhatsApp module (all routes sit behind the `admin` middleware and re-check the role).
 * The integration's credentials/token/enable switch live in Admin > Integrations > WhatsApp (Green API); this
 * controller only manages groups, members, course mapping, synchronization, attachments and summary runs.
 * Student-visible content is never exposed here beyond what an admin needs to manage (no message bodies).
 */
class AdminWhatsAppController extends Controller
{
    public function __construct(private readonly GreenApiClient $greenApi)
    {
    }

    /** Integration state at a glance, with a link to the credentials tab. */
    public function status(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        return response()->json(['data' => [
            'enabled' => (bool) config('services.whatsapp.enabled', false),
            'credentials_configured' => $this->greenApi->hasCredentials(),
            'webhook_token_configured' => filled(config('services.whatsapp.webhook_secret')),
            'webhook_url' => rtrim((string) config('app.url'), '/').'/api/v1/webhooks/whatsapp',
            'webhook_auth' => 'Authorization: Bearer <webhook token> (Green API "webhookUrlToken"); Green API does not sign webhook bodies.',
            'integration_tab' => '/admin/integrations?tab=whatsapp_green_api',
            'history_note' => 'Green API returns at most the last 1000 messages of a chat; messages from before the connection are not available.',
            'groups' => WhatsAppGroup::count(),
            'approved_groups' => WhatsAppGroup::where('admin_approved', true)->count(),
            'messages' => WhatsAppMessage::count(),
            'attachments_pending' => WhatsAppAttachment::where('download_status', 'pending')->count(),
            'attachments_failed' => WhatsAppAttachment::where('download_status', 'failed')->count(),
            'runs_failed' => WhatsAppSummaryRun::where('status', 'failed')->count(),
            'last_message_at' => WhatsAppMessage::max('sent_at'),
        ]]);
    }

    public function listGroups(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $groups = WhatsAppGroup::with(['approver:id,name', 'courseApprovals.course:id,name,user_id'])
            ->withCount([
                'messages as messages_count',
                'members as members_count' => fn ($q) => $q->where('status', 'active'),
            ])->orderByDesc('created_at')->limit(200)->get()
            ->map(fn (WhatsAppGroup $g) => [
                'id' => $g->id, 'chat_id' => $g->chat_id, 'name' => $g->name, 'member_count' => $g->member_count,
                'admin_approved' => $g->admin_approved, 'active' => $g->active,
                'approved_at' => $g->approved_at?->toIso8601String(), 'approver' => $g->approver?->name,
                'messages_count' => $g->messages_count, 'members_count' => $g->members_count,
                'last_message_at' => $g->last_message_at?->toIso8601String(),
                'last_sync_at' => $g->last_sync_at?->toIso8601String(), 'last_sync_error' => $g->last_sync_error,
                'attachments' => [
                    'downloaded' => $this->attachmentCount($g->id, 'downloaded'),
                    'pending' => $this->attachmentCount($g->id, 'pending'),
                    'failed' => $this->attachmentCount($g->id, 'failed'),
                ],
                'courses' => $g->courseApprovals->where('status', 'active')->map(fn ($a) => [
                    'approval_id' => $a->id, 'course_id' => $a->course_id, 'course' => $a->course?->name, 'student_id' => $a->course?->user_id,
                ])->values(),
            ]);

        return response()->json(['data' => $groups]);
    }

    /** Pulls the chat list from Green API. New groups are NEVER approved automatically. */
    public function syncGroups(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        if (! config('services.whatsapp.enabled', false)) {
            return response()->json(['ok' => false, 'reason' => 'The WhatsApp integration is switched off (Admin > Integrations).', 'code' => 'WHATSAPP_DISABLED'], 503);
        }
        if (! $this->greenApi->hasCredentials()) {
            return response()->json(['ok' => false, 'reason' => 'Green API instance id and token are not configured (Admin > Integrations).', 'code' => 'WHATSAPP_NOT_CONFIGURED'], 503);
        }

        try {
            $chats = $this->greenApi->listChats();
        } catch (\Throwable $e) {
            return response()->json(['ok' => false, 'reason' => Redactor::clean($e->getMessage(), [], 200), 'code' => 'WHATSAPP_PROVIDER_ERROR'], 502);
        }

        $upserted = 0;
        foreach ($chats as $chat) {
            $chatId = $chat['id'] ?? null;
            if (! is_string($chatId) || ! str_ends_with($chatId, '@g.us')) {
                continue;
            }
            WhatsAppGroup::updateOrCreate(['chat_id' => $chatId], [
                'name' => mb_substr((string) ($chat['name'] ?? $chatId), 0, 250), 'member_count' => (int) ($chat['memberCount'] ?? 0),
                'instance_id' => config('services.whatsapp.id_instance'), 'meta' => ['id' => $chatId, 'name' => $chat['name'] ?? null],
            ]);
            $upserted++;
        }
        WhatsAppAuditLog::record('group_synced', null, null, $request->user()->id, "Synced {$upserted} groups from Green API");

        return response()->json(['ok' => true, 'synced' => $upserted]);
    }

    public function approveGroup(Request $request, int $id): JsonResponse
    {
        $this->authorizeAdmin($request);
        $group = WhatsAppGroup::findOrFail($id);
        $group->update(['admin_approved' => true, 'active' => true, 'approved_at' => now(), 'approved_by' => $request->user()->id]);
        WhatsAppAuditLog::record('group_approved', $group->id, null, $request->user()->id, 'Admin approved the group');

        return response()->json(['ok' => true, 'group' => $group->fresh()]);
    }

    /** Rejecting stops ingestion at once and removes student access (memberships are kept for history). */
    public function rejectGroup(Request $request, int $id): JsonResponse
    {
        $this->authorizeAdmin($request);
        $group = WhatsAppGroup::findOrFail($id);
        $group->update(['admin_approved' => false, 'active' => false]);
        WhatsAppAuditLog::record('group_rejected', $group->id, null, $request->user()->id, 'Admin rejected the group');

        return response()->json(['ok' => true]);
    }

    public function syncMessages(Request $request, int $id): JsonResponse
    {
        $this->authorizeAdmin($request);
        $group = WhatsAppGroup::findOrFail($id);
        if (! $group->acceptsMessages()) {
            return response()->json(['message' => 'Approve the group first.'], 422);
        }
        SyncWhatsAppMessagesJob::dispatch($group->id);

        return response()->json(['ok' => true, 'queued' => true], 202);
    }

    // ── members ──────────────────────────────────────────────────────────────

    public function members(Request $request, int $id): JsonResponse
    {
        $this->authorizeAdmin($request);
        $rows = WhatsAppGroupMember::with('user:id,name,email')->where('whatsapp_group_id', $id)->orderBy('id')->get()
            ->map(fn ($m) => ['id' => $m->id, 'status' => $m->status, 'user_id' => $m->user_id, 'name' => $m->user?->name, 'email' => $m->user?->email, 'created_at' => $m->created_at?->toIso8601String()]);

        return response()->json(['data' => $rows]);
    }

    public function addMember(Request $request, int $id): JsonResponse
    {
        $this->authorizeAdmin($request);
        $group = WhatsAppGroup::findOrFail($id);
        $data = $request->validate(['email' => ['required', 'email'], 'user_id' => ['nullable', 'integer']]);
        $student = User::where('email', $data['email'])->where('role', 'student')->first();
        if (! $student) {
            return response()->json(['message' => 'No student account has that email.'], 422);
        }
        $member = WhatsAppGroupMember::updateOrCreate(
            ['whatsapp_group_id' => $group->id, 'user_id' => $student->id],
            ['status' => 'active', 'added_by' => $request->user()->id, 'revoked_by' => null, 'revoked_at' => null],
        );
        WhatsAppAuditLog::record('member_added', $group->id, null, $request->user()->id, "Student {$student->id} authorized");

        return response()->json(['ok' => true, 'member_id' => $member->id], 201);
    }

    public function removeMember(Request $request, int $id): JsonResponse
    {
        $this->authorizeAdmin($request);
        $member = WhatsAppGroupMember::findOrFail($id);
        $member->update(['status' => 'revoked', 'revoked_by' => $request->user()->id, 'revoked_at' => now()]);
        WhatsAppAuditLog::record('member_revoked', $member->whatsapp_group_id, null, $request->user()->id, "Student {$member->user_id} access removed");

        return response()->json(['ok' => true]);
    }

    /** Students matching a search (for member and course mapping). */
    public function students(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);
        $q = trim((string) $request->query('q', ''));
        $rows = User::where('role', 'student')->when($q !== '', fn ($w) => $w->where(fn ($x) => $x->where('email', 'like', '%'.str_replace(['%', '_'], ['\%', '\_'], $q).'%')->orWhere('name', 'like', '%'.str_replace(['%', '_'], ['\%', '\_'], $q).'%')))
            ->orderBy('name')->limit(15)->get(['id', 'name', 'email']);

        return response()->json(['data' => $rows]);
    }

    public function studentCourses(Request $request, int $userId): JsonResponse
    {
        $this->authorizeAdmin($request);

        return response()->json(['data' => Course::where('user_id', $userId)->orderBy('name')->get(['id', 'name'])]);
    }

    // ── group <-> course mapping ─────────────────────────────────────────────

    public function createApproval(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);
        $data = $request->validate([
            'whatsapp_group_id' => ['required', 'integer', Rule::exists('whatsapp_groups', 'id')],
            'course_id' => ['required', 'integer', Rule::exists('courses', 'id')],
            'admin_note' => ['nullable', 'string', 'max:1000'],
        ]);
        $group = WhatsAppGroup::findOrFail($data['whatsapp_group_id']);
        if (! $group->admin_approved) {
            return response()->json(['message' => 'Group must be admin-approved before it can be linked to a course.'], 422);
        }
        $approval = GroupCourseApproval::updateOrCreate(
            ['whatsapp_group_id' => $data['whatsapp_group_id'], 'course_id' => $data['course_id']],
            ['status' => 'active', 'approved_by' => $request->user()->id, 'approved_at' => now(), 'revoked_by' => null, 'revoked_at' => null, 'admin_note' => $data['admin_note'] ?? null],
        );
        WhatsAppAuditLog::record('group_course_approved', $data['whatsapp_group_id'], null, $request->user()->id, "Linked to course {$data['course_id']}");

        return response()->json(['ok' => true, 'approval' => $approval->load(['group', 'course'])], 201);
    }

    public function revokeApproval(Request $request, int $id): JsonResponse
    {
        $this->authorizeAdmin($request);
        $approval = GroupCourseApproval::findOrFail($id);
        if ($approval->status !== 'revoked') {
            $approval->update(['status' => 'revoked', 'revoked_by' => $request->user()->id, 'revoked_at' => now()]);
            WhatsAppAuditLog::record('group_revoked', $approval->whatsapp_group_id, null, $request->user()->id, "Revoked course link {$id}");
        }

        return response()->json(['ok' => true]);
    }

    // ── attachments ──────────────────────────────────────────────────────────

    public function attachments(Request $request, int $id): JsonResponse
    {
        $this->authorizeAdmin($request);
        $rows = WhatsAppAttachment::whereHas('message', fn ($q) => $q->where('whatsapp_group_id', $id))->with('message:id,sent_at')->orderByDesc('id')->limit(100)->get()
            ->map(fn ($a) => [
                'id' => $a->id, 'filename' => $a->filename, 'mime_type' => $a->mime_type, 'size' => $a->file_size_bytes,
                'status' => $a->download_status, 'error' => $a->download_error, 'sent_at' => $a->message?->sent_at?->toIso8601String(),
            ]);

        return response()->json(['data' => $rows]);
    }

    public function retryAttachment(Request $request, int $id): JsonResponse
    {
        $this->authorizeAdmin($request);
        $attachment = WhatsAppAttachment::findOrFail($id);
        if ($attachment->download_status !== 'failed' || ! $attachment->green_api_url) {
            return response()->json(['message' => 'Only a failed download that still has its source address can be retried.'], 422);
        }
        $attachment->update(['download_status' => 'pending', 'download_error' => null]);
        DownloadWhatsAppAttachmentJob::dispatch($attachment->id);

        return response()->json(['ok' => true], 202);
    }

    // ── summary generation history ───────────────────────────────────────────

    public function runs(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);
        $status = $request->query('status');
        $rows = WhatsAppSummaryRun::with(['group:id,name', 'user:id,name,email'])
            ->when(is_string($status) && $status !== '', fn ($q) => $q->where('status', $status))->orderByDesc('id')->limit(100)->get()
            ->map(fn ($r) => [
                'id' => $r->id, 'group' => $r->group?->name, 'student' => $r->user?->email, 'from' => $r->from_date?->toDateString(), 'to' => $r->to_date?->toDateString(),
                'status' => $r->status, 'message_count' => $r->message_count, 'attempts' => $r->attempts, 'error_code' => $r->error_code, 'error_message' => $r->error_message,
                'summary_id' => $r->summary_id, 'created_at' => $r->created_at?->toIso8601String(),
            ]);

        return response()->json(['data' => $rows]);
    }

    public function retryRun(Request $request, int $id): JsonResponse
    {
        $this->authorizeAdmin($request);
        $run = WhatsAppSummaryRun::findOrFail($id);
        if ($run->status !== 'failed') {
            return response()->json(['message' => 'Only a failed run can be retried.'], 422);
        }
        $run->update(['status' => 'queued', 'error_code' => null, 'error_message' => null, 'lecture_id' => null]);
        GenerateWhatsAppSummaryJob::dispatch($run->id);
        WhatsAppAuditLog::record('summary_retried', $run->whatsapp_group_id, null, $request->user()->id, "Run {$run->id}");

        return response()->json(['ok' => true], 202);
    }

    public function auditLog(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);
        $log = WhatsAppAuditLog::with(['group:id,name', 'actor:id,name'])->orderByDesc('created_at')->limit(200)->get()
            ->map(fn ($l) => ['id' => $l->id, 'action' => $l->action, 'group' => $l->group?->name, 'actor' => $l->actor?->name, 'detail' => $l->detail, 'created_at' => $l->created_at?->toIso8601String()]);

        return response()->json(['data' => $log]);
    }

    private function attachmentCount(int $groupId, string $status): int
    {
        return WhatsAppAttachment::where('download_status', $status)->whereHas('message', fn ($q) => $q->where('whatsapp_group_id', $groupId))->count();
    }

    private function authorizeAdmin(Request $request): void
    {
        if ($request->user()?->role !== 'admin') {
            abort(403, 'Admin access required.');
        }
    }
}
