<?php

namespace App\Services;

use App\Models\Conversation;
use App\Models\ForumReply;
use App\Models\ForumThread;
use App\Models\MentorSession;
use App\Models\StudentAssignment;
use App\Models\StudentGoal;
use App\Models\StudentReminder;
use App\Models\UserAssistantPreference;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Builds a privacy-oriented JSON dump of data the authenticated user owns.
 * Other users' PII, payment secrets, admin-only rows and raw Google tokens are omitted.
 */
class DataExportService
{
    public function build(User $user): array
    {
        $user->loadMissing(['college:id,name', 'major:id,name']);

        return [
            'exported_at' => now()->toIso8601String(),
            'format_version' => 1,
            'profile' => $this->profile($user),
            'courses' => $this->courses($user),
            'books' => $this->books($user),
            'lectures' => $this->lectures($user),
            'flashcard_decks' => $this->flashcardDecks($user),
            'glossary_terms' => $this->glossary($user),
            'calendar_events' => $this->calendarEvents($user),
            'sessions_as_student' => $this->sessionsAsStudent($user),
            'conversations' => $this->conversations($user),
            'forum_posts' => $this->forumThreads($user),
            'forum_replies' => $this->forumReplies($user),
            'notifications' => $this->notifications($user),
            'planner_assignments' => $this->plannerAssignments($user),
            'planner_goals' => $this->plannerGoals($user),
            'planner_reminders' => $this->plannerReminders($user),
            'assistant_preferences' => $this->assistantPreferences($user),
        ];
    }

    private function profile(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'phone' => $user->phone,
            'role' => $user->role,
            'locale' => $user->locale,
            'country' => $user->country,
            'college' => $user->college?->only(['id', 'name']),
            'major' => $user->major?->only(['id', 'name']),
            'study_year' => $user->study_year,
            'bio' => $user->bio,
            'level' => $user->level,
            'status' => $user->status,
            'notification_preferences' => $user->notificationPreferences(),
            'email_verified_at' => $user->email_verified_at?->toIso8601String(),
            'created_at' => $user->created_at?->toIso8601String(),
            // Connection flags only — never raw OAuth tokens.
            'google_calendar_connected' => filled($user->google_refresh_token),
            'has_avatar' => filled($user->avatar_path),
        ];
    }

    private function courses(User $user): array
    {
        return $user->courses()
            ->orderBy('id')
            ->get(['id', 'name', 'color', 'created_at', 'updated_at'])
            ->map(fn ($course) => [
                'id' => $course->id,
                'name' => $course->name,
                'color' => $course->color,
                'created_at' => $course->created_at?->toIso8601String(),
                'updated_at' => $course->updated_at?->toIso8601String(),
            ])
            ->all();
    }

    private function books(User $user): array
    {
        return $user->books()
            ->orderBy('id')
            ->get(['id', 'course_id', 'title', 'author', 'language', 'pages', 'file_size', 'mime', 'created_at', 'updated_at'])
            ->map(fn ($book) => [
                'id' => $book->id,
                'course_id' => $book->course_id,
                'title' => $book->title,
                'author' => $book->author,
                'language' => $book->language,
                'pages' => $book->pages,
                'file_size' => $book->file_size,
                'mime' => $book->mime,
                'created_at' => $book->created_at?->toIso8601String(),
                'updated_at' => $book->updated_at?->toIso8601String(),
            ])
            ->all();
    }

    private function lectures(User $user): array
    {
        return $user->lectures()
            ->withTrashed()
            ->with(['summary:id,lecture_id,title,content_markdown,content_html,transcript,language,created_at,updated_at'])
            ->orderBy('id')
            ->get([
                'id', 'course_id', 'book_id', 'title', 'lecture_no', 'language',
                'duration_seconds', 'status', 'progress', 'progress_stage',
                'created_at', 'updated_at', 'archived_at',
            ])
            ->map(function ($lecture) {
                $summary = $lecture->summary;

                return [
                    'id' => $lecture->id,
                    'course_id' => $lecture->course_id,
                    'book_id' => $lecture->book_id,
                    'title' => $lecture->title,
                    'lecture_no' => $lecture->lecture_no,
                    'language' => $lecture->language,
                    'duration_seconds' => $lecture->duration_seconds,
                    'status' => $lecture->status instanceof \BackedEnum
                        ? $lecture->status->value
                        : (string) $lecture->status,
                    'progress' => $lecture->progress,
                    'progress_stage' => $lecture->progress_stage,
                    'created_at' => $lecture->created_at?->toIso8601String(),
                    'updated_at' => $lecture->updated_at?->toIso8601String(),
                    'archived_at' => $lecture->archived_at?->toIso8601String(),
                    'summary' => $summary ? [
                        'id' => $summary->id,
                        'title' => $summary->title,
                        'language' => $summary->language,
                        'content_markdown' => $summary->content_markdown,
                        'content_html' => $summary->content_html,
                        'transcript' => $summary->transcript,
                        'created_at' => $summary->created_at?->toIso8601String(),
                        'updated_at' => $summary->updated_at?->toIso8601String(),
                    ] : null,
                ];
            })
            ->all();
    }

    private function flashcardDecks(User $user): array
    {
        return $user->flashcardDecks()
            ->with(['flashcards' => fn ($q) => $q->orderBy('id')])
            ->orderBy('id')
            ->get()
            ->map(fn ($deck) => [
                'id' => $deck->id,
                'course_id' => $deck->course_id,
                'lecture_id' => $deck->lecture_id,
                'name' => $deck->name,
                'created_at' => $deck->created_at?->toIso8601String(),
                'updated_at' => $deck->updated_at?->toIso8601String(),
                'flashcards' => $deck->flashcards->map(fn ($card) => [
                    'id' => $card->id,
                    'front' => $card->front,
                    'back' => $card->back,
                    'source_summary_id' => $card->source_summary_id,
                    'repetitions' => $card->repetitions,
                    'interval_days' => $card->interval_days,
                    'ease_factor' => $card->ease_factor,
                    'due_at' => $card->due_at?->toIso8601String(),
                    'last_reviewed_at' => $card->last_reviewed_at?->toIso8601String(),
                    'lapses' => $card->lapses,
                    'created_at' => $card->created_at?->toIso8601String(),
                ])->all(),
            ])
            ->all();
    }

    private function plannerAssignments(User $user): array
    {
        return StudentAssignment::where('user_id', $user->id)->orderBy('id')->get()->map(fn (StudentAssignment $a) => [
            'id' => $a->id, 'title' => $a->title, 'due_at' => $a->due_at?->toIso8601String(), 'course_id' => $a->course_id,
            'status' => $a->status, 'notes' => $a->notes, 'created_at' => $a->created_at?->toIso8601String(), 'updated_at' => $a->updated_at?->toIso8601String(),
        ])->all();
    }

    private function plannerGoals(User $user): array
    {
        return StudentGoal::where('user_id', $user->id)->orderBy('id')->get()->map(fn (StudentGoal $g) => [
            'id' => $g->id, 'title' => $g->title, 'target' => $g->target, 'progress' => $g->progress, 'period' => $g->period,
            'created_at' => $g->created_at?->toIso8601String(), 'updated_at' => $g->updated_at?->toIso8601String(),
        ])->all();
    }

    private function plannerReminders(User $user): array
    {
        return StudentReminder::where('user_id', $user->id)->orderBy('id')->get()->map(fn (StudentReminder $r) => [
            'id' => $r->id, 'title' => $r->title, 'remind_at' => $r->remind_at?->toIso8601String(), 'sent_at' => $r->sent_at?->toIso8601String(),
            'channel' => $r->channel, 'related_type' => $r->related_type ? class_basename($r->related_type) : null, 'related_id' => $r->related_id,
            'created_at' => $r->created_at?->toIso8601String(),
        ])->all();
    }

    private function assistantPreferences(User $user): array
    {
        $p = UserAssistantPreference::where('user_id', $user->id)->first();

        return $p === null ? [] : [
            'personal_context_enabled' => (bool) $p->personal_context_enabled,
            'wellbeing_suggestions_enabled' => (bool) $p->wellbeing_suggestions_enabled,
            'wellbeing_consented_at' => $p->wellbeing_consented_at?->toIso8601String(),
        ];
    }

    private function glossary(User $user): array
    {
        return $user->glossaryTerms()
            ->orderBy('id')
            ->get(['id', 'summary_id', 'term', 'definition', 'source', 'created_at', 'updated_at'])
            ->map(fn ($term) => [
                'id' => $term->id,
                'summary_id' => $term->summary_id,
                'term' => $term->term,
                'definition' => $term->definition,
                'source' => $term->source,
                'created_at' => $term->created_at?->toIso8601String(),
                'updated_at' => $term->updated_at?->toIso8601String(),
            ])
            ->all();
    }

    private function calendarEvents(User $user): array
    {
        return $user->calendarEvents()
            ->orderBy('id')
            ->get()
            ->map(fn ($event) => [
                'id' => $event->id,
                'title' => $event->title,
                'description' => $event->description,
                'location' => $event->location,
                'starts_at' => $event->starts_at?->toIso8601String(),
                'ends_at' => $event->ends_at?->toIso8601String(),
                'is_all_day' => (bool) $event->is_all_day,
                'google_synced' => filled($event->google_event_id),
                'created_at' => $event->created_at?->toIso8601String(),
                'updated_at' => $event->updated_at?->toIso8601String(),
            ])
            ->all();
    }

    private function sessionsAsStudent(User $user): array
    {
        return MentorSession::query()
            ->where('student_id', $user->id)
            ->orderBy('id')
            ->get([
                'id', 'mentor_id', 'type', 'status', 'scheduled_at', 'duration_minutes',
                'timezone', 'topic', 'note', 'price_cents', 'payment_status',
                'cancel_reason', 'completed_at', 'cancelled_at', 'created_at', 'updated_at',
            ])
            ->map(fn ($session) => [
                'id' => $session->id,
                // Opaque counterpart id only — no mentor email/name/phone.
                'mentor_id' => $session->mentor_id,
                'type' => $session->type,
                'status' => $session->status,
                'scheduled_at' => $session->scheduled_at?->toIso8601String(),
                'duration_minutes' => $session->duration_minutes,
                'timezone' => $session->timezone,
                'topic' => $session->topic,
                'note' => $session->note,
                'price_cents' => $session->price_cents,
                'payment_status' => $session->payment_status,
                'cancel_reason' => $session->cancel_reason,
                'completed_at' => $session->completed_at?->toIso8601String(),
                'cancelled_at' => $session->cancelled_at?->toIso8601String(),
                'created_at' => $session->created_at?->toIso8601String(),
                'updated_at' => $session->updated_at?->toIso8601String(),
            ])
            ->all();
    }

    private function conversations(User $user): array
    {
        /** @var Collection<int, Conversation> $rows */
        $rows = Conversation::query()
            ->where(fn ($q) => $q->where('student_id', $user->id)->orWhere('mentor_id', $user->id))
            ->with(['messages' => fn ($q) => $q->orderBy('id')])
            ->orderBy('id')
            ->get();

        return $rows->map(function (Conversation $conversation) use ($user) {
            $role = $conversation->student_id === $user->id ? 'student' : 'mentor';

            return [
                'id' => $conversation->id,
                'subject' => $conversation->subject,
                'my_role' => $role,
                'counterpart_user_id' => $role === 'student'
                    ? $conversation->mentor_id
                    : $conversation->student_id,
                'last_message_at' => $conversation->last_message_at?->toIso8601String(),
                'created_at' => $conversation->created_at?->toIso8601String(),
                'messages' => $conversation->messages->map(fn ($message) => [
                    'id' => $message->id,
                    'sender_is_me' => $message->sender_id === $user->id,
                    'body' => $message->body,
                    'read_at' => $message->read_at?->toIso8601String(),
                    'created_at' => $message->created_at?->toIso8601String(),
                ])->all(),
            ];
        })->all();
    }

    private function forumThreads(User $user): array
    {
        return ForumThread::query()
            ->where('user_id', $user->id)
            ->orderBy('id')
            ->get(['id', 'title', 'category', 'body', 'pinned', 'status', 'created_at', 'updated_at'])
            ->map(fn ($thread) => [
                'id' => $thread->id,
                'title' => $thread->title,
                'category' => $thread->category,
                'body' => $thread->body,
                'pinned' => (bool) $thread->pinned,
                'status' => $thread->status,
                'created_at' => $thread->created_at?->toIso8601String(),
                'updated_at' => $thread->updated_at?->toIso8601String(),
            ])
            ->all();
    }

    private function forumReplies(User $user): array
    {
        return ForumReply::query()
            ->where('user_id', $user->id)
            ->orderBy('id')
            ->get(['id', 'thread_id', 'body', 'created_at', 'updated_at'])
            ->map(fn ($reply) => [
                'id' => $reply->id,
                'thread_id' => $reply->thread_id,
                'body' => $reply->body,
                'created_at' => $reply->created_at?->toIso8601String(),
                'updated_at' => $reply->updated_at?->toIso8601String(),
            ])
            ->all();
    }

    private function notifications(User $user): array
    {
        return $user->appNotifications()
            ->orderBy('id')
            ->get(['id', 'type', 'title', 'body', 'action_url', 'data', 'read_at', 'created_at'])
            ->map(fn ($notification) => [
                'id' => $notification->id,
                'type' => $notification->type,
                'title' => $notification->title,
                'body' => $notification->body,
                'action_url' => $notification->action_url,
                'data' => $notification->data ?? [],
                'read_at' => $notification->read_at?->toIso8601String(),
                'created_at' => $notification->created_at?->toIso8601String(),
            ])
            ->all();
    }
}
