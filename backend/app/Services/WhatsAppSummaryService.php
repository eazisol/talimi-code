<?php

namespace App\Services;

use App\Enums\LectureStatus;
use App\Jobs\GenerateWhatsAppSummaryJob;
use App\Jobs\ProcessLectureJob;
use App\Models\Course;
use App\Models\GroupCourseApproval;
use App\Models\Lecture;
use App\Models\Summary;
use App\Models\User;
use App\Models\WhatsAppAuditLog;
use App\Models\WhatsAppGroup;
use App\Models\WhatsAppGroupMember;
use App\Models\WhatsAppMessage;
use App\Models\WhatsAppSummaryRun;
use Carbon\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * WhatsApp group digest -> Talimi summary.
 *
 * Access is ONLY an active admin-granted membership of an approved, active group (never a phone match, never a
 * course guess). The messages are turned into an anonymised transcript (members become "Member 1..n": no phone
 * number or name ever reaches the AI or the stored text) and then go through the SAME pipeline as a pasted-notes
 * summary (lecture source_type=manual -> ProcessLectureJob), so the result is an ordinary summary with
 * flashcards/quiz/glossary/Ask AI and shows up in the Study workspace.
 */
class WhatsAppSummaryService
{
    /** Admin > Platform Settings: communication.whatsapp_max_days (recommended 30). */
    public static function maxDays(): int
    {
        return max(1, (int) config('platform.whatsapp.max_days', 30));
    }

    private const MAX_CHARS = 120_000;

    public function accessibleGroup(User $user, int $groupId): ?WhatsAppGroup
    {
        $group = WhatsAppGroup::where('id', $groupId)->where('admin_approved', true)->where('active', true)->first();
        if (! $group) {
            return null;
        }
        $member = WhatsAppGroupMember::where('whatsapp_group_id', $group->id)->where('user_id', $user->id)->where('status', 'active')->exists();

        return $member ? $group : null;
    }

    /** Creates (or returns the in-flight twin of) a summary request and queues it. */
    public function request(User $user, WhatsAppGroup $group, Carbon $from, Carbon $to): WhatsAppSummaryRun
    {
        $existing = WhatsAppSummaryRun::where('user_id', $user->id)->where('whatsapp_group_id', $group->id)
            ->whereDate('from_date', $from->toDateString())->whereDate('to_date', $to->toDateString())
            ->whereIn('status', ['queued', 'processing'])->first();
        if ($existing) {
            return $existing; // double click / retry: never bill twice
        }

        $count = WhatsAppMessage::where('whatsapp_group_id', $group->id)->whereBetween('sent_at', [$from->copy()->startOfDay(), $to->copy()->endOfDay()])->whereNotNull('body')->count();
        $count = min($count, max(1, (int) config('platform.whatsapp.max_messages_per_summary', 1000)));
        $run = WhatsAppSummaryRun::create([
            'user_id' => $user->id, 'whatsapp_group_id' => $group->id, 'from_date' => $from->toDateString(), 'to_date' => $to->toDateString(),
            'status' => $count === 0 ? 'no_messages' : 'queued', 'message_count' => $count,
        ]);
        if ($count > 0) {
            GenerateWhatsAppSummaryJob::dispatch($run->id);
        }

        return $run;
    }

    /**
     * The anonymised transcript for a group and date range (members become "Member 1..n"), or null when there is nothing to summarise.
     * Used by the real summary run and by the Admin > Integrations summary test, so both always see the same text.
     *
     * @return array{text: string, count: int}|null
     */
    public function buildTranscript(WhatsAppGroup $group, Carbon $from, Carbon $to): ?array
    {
        $limit = max(1, (int) config('platform.whatsapp.max_messages_per_summary', 1000));
        $messages = WhatsAppMessage::where('whatsapp_group_id', $group->id)->whereBetween('sent_at', [$from, $to])
            ->whereNotNull('body')->orderByDesc('sent_at')->limit($limit)->get(['body', 'sender_jid', 'sent_at'])->sortBy('sent_at')->values();
        if ($messages->isEmpty()) {
            return null;
        }
        $aliases = [];
        $lines = [];
        foreach ($messages as $m) {
            $key = $m->sender_jid ?: 'unknown';
            $aliases[$key] ??= 'Member '.(count($aliases) + 1);
            $lines[] = '['.$m->sent_at->format('Y-m-d H:i').'] '.$aliases[$key].': '.trim($m->body);
        }
        $text = implode("\n", $lines);
        if (mb_strlen($text) > self::MAX_CHARS) {
            $text = "[Earlier messages were left out: the range was too long]\n".mb_substr($text, -self::MAX_CHARS);
        }

        return ['text' => "WhatsApp study group \"{$group->name}\", {$from->toDateString()} to {$to->toDateString()}.\n"
            ."Summarise the discussion for a student catching up: key topics, decisions, deadlines, questions and shared resources.\n\n".$text, 'count' => $messages->count()];
    }

    /** Builds the anonymised transcript and starts the shared summary pipeline. Runs inside the queue job. */
    public function process(WhatsAppSummaryRun $run): void
    {
        $run->update(['status' => 'processing', 'attempts' => $run->attempts + 1, 'error_code' => null, 'error_message' => null]);
        $user = User::findOrFail($run->user_id);
        $group = WhatsAppGroup::findOrFail($run->whatsapp_group_id);

        // Access can be revoked between the request and the job: re-check.
        if (! $this->accessibleGroup($user, $group->id)) {
            $this->fail($run, 'access_revoked', 'Access to this group was removed.');

            return;
        }

        $from = Carbon::parse($run->from_date)->startOfDay();
        $to = Carbon::parse($run->to_date)->endOfDay();
        $built = $this->buildTranscript($group, $from, $to);
        if ($built === null) {
            $run->update(['status' => 'no_messages', 'message_count' => 0]);

            return;
        }
        $text = $built['text'];
        $messages = collect(range(1, $built['count']));

        $dir = "documents/{$user->id}/whatsapp";
        $path = $dir.'/'.Str::uuid().'.txt';
        Storage::disk('private')->put($path, $text);

        $courseId = $this->courseFor($user, $group);
        $lectureNo = (int) Lecture::where('user_id', $user->id)->where('course_id', $courseId)->max('lecture_no') + 1;
        $lecture = Lecture::create([
            'user_id' => $user->id, 'course_id' => $courseId,
            'title' => Str::limit("WhatsApp - {$group->name} ({$from->toDateString()} - {$to->toDateString()})", 240),
            'lecture_no' => $lectureNo, 'language' => 'auto', 'use_course_context' => false,
            'source_type' => 'manual', 'document_path' => $path,
            'status' => LectureStatus::Queued, 'progress' => Lecture::STAGE_PROGRESS['queued'], 'progress_stage' => 'queued',
        ]);
        $run->update(['lecture_id' => $lecture->id, 'message_count' => $built['count']]);
        WhatsAppAuditLog::record('summary_started', $group->id, null, $user->id, "Run {$run->id}: {$built['count']} messages");

        ProcessLectureJob::dispatch($lecture);
    }

    /** Brings the run in line with its lecture (queued -> processing -> ready/failed). Safe to call on every read. */
    public function sync(WhatsAppSummaryRun $run): WhatsAppSummaryRun
    {
        if (! $run->isActive() || ! $run->lecture_id) {
            return $run;
        }
        $lecture = Lecture::find($run->lecture_id);
        if (! $lecture) {
            $this->fail($run, 'lecture_missing', 'The summary job disappeared. Please try again.');

            return $run->fresh();
        }
        $status = $lecture->status instanceof LectureStatus ? $lecture->status->value : (string) $lecture->status;
        if ($status === 'ready') {
            $summary = Summary::where('lecture_id', $lecture->id)->first();
            if ($summary) {
                $summary->forceFill(['source' => 'whatsapp', 'source_ref' => (string) $run->whatsapp_group_id])->save();
                $run->update(['status' => 'ready', 'summary_id' => $summary->id]);
            }
        } elseif ($status === 'failed') {
            $this->fail($run, 'generation_failed', 'The summary could not be generated. Please try again.');
        }

        return $run->fresh();
    }

    public function fail(WhatsAppSummaryRun $run, string $code, string $message): void
    {
        $run->update(['status' => 'failed', 'error_code' => $code, 'error_message' => mb_substr($message, 0, 380)]);
        WhatsAppAuditLog::record('summary_failed', $run->whatsapp_group_id, null, $run->user_id, "Run {$run->id}: {$code}");
    }

    private function courseFor(User $user, WhatsAppGroup $group): int
    {
        $mapped = GroupCourseApproval::where('whatsapp_group_id', $group->id)->where('status', 'active')
            ->whereHas('course', fn ($q) => $q->where('user_id', $user->id))->value('course_id');
        if ($mapped) {
            return (int) $mapped;
        }

        return Course::firstOrCreate(['user_id' => $user->id, 'name' => 'WhatsApp groups'], ['color' => 'bg-secondary'])->id;
    }
}
