<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\AiNotConfiguredException;
use App\Exceptions\AiRequestFailedException;
use App\Http\Controllers\Controller;
use App\Support\AiErrorResponder;
use App\Models\AssistantConversation;
use App\Models\CalendarEvent;
use App\Models\MentorProfile;
use App\Models\MentorSession;
use App\Models\StudentAssignment;
use App\Models\StudentGoal;
use App\Models\StudentReminder;
use App\Models\User;
use App\Models\UserAssistantPreference;
use App\Services\AiService;
use App\Services\AiUsageGuard;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Free-text chat for the in-app assistant. The model answers from a short
 * product guide plus the recent turns of the saved conversation, so it can
 * point students at the right screen instead of guessing.
 *
 * Batch 9 / G5: optional private academic context (never shared with marketplace).
 * G6 scaffold: soft study-balance tips only when platform flag + consent agree.
 * G7: structured provider-search handoff metadata (no invented rankings / no auto-book).
 */
class AssistantController extends Controller
{
    private const LANGUAGE_NAMES = ['en' => 'English', 'ar' => 'Arabic', 'he' => 'Hebrew'];

    /** Saved chats, newest first. */
    public function conversations(Request $request): JsonResponse
    {
        $rows = $request->user()->assistantConversations()
            ->latest('updated_at')
            ->limit(50)
            ->get(['id', 'title', 'locale', 'messages', 'updated_at'])
            ->map(fn (AssistantConversation $c) => [
                'id' => $c->id,
                'title' => $c->title,
                'locale' => $c->locale,
                'message_count' => count($c->messages ?? []),
                'updated_at' => $c->updated_at?->toIso8601String(),
            ]);

        return response()->json(['data' => $rows]);
    }

    public function conversation(Request $request, int $id): JsonResponse
    {
        $conversation = $request->user()->assistantConversations()->findOrFail($id);

        return response()->json(['conversation' => $this->row($conversation)]);
    }

    public function destroy(Request $request, int $id): JsonResponse
    {
        $request->user()->assistantConversations()->findOrFail($id)->delete();

        return response()->json(['message' => 'Conversation deleted']);
    }

    public function chat(Request $request, AiService $ai): JsonResponse
    {
        $data = $request->validate([
            'message' => ['required', 'string', 'max:4000'],
            'conversation_id' => ['nullable', 'integer'],
            'locale' => ['nullable', 'in:en,ar,he'],
            'page' => ['nullable', 'string', 'max:300'],
        ]);

        $user = $request->user();
        $message = trim($data['message']);
        $locale = $data['locale'] ?? ($user->locale ?: 'en');
        $prefs = $this->prefsFor($user);

        // Continue the saved chat, or open one named after this first question.
        $conversation = isset($data['conversation_id'])
            ? $user->assistantConversations()->findOrFail($data['conversation_id'])
            : new AssistantConversation([
                'user_id' => $user->id,
                'title' => AssistantConversation::titleFor($message),
                'locale' => $locale,
                'messages' => [],
            ]);

        $context = $this->guide((string) ($user->role ?: 'student'), $user->name, $data['page'] ?? null, $locale);
        $context .= $this->safetyRules($prefs);

        if ($prefs->personalContextActive()) {
            $context .= "\n\n".$this->personalContextBlock($user);
        }

        if ($prefs->wellbeingActive()) {
            $context .= "\n\n".$this->wellbeingGuidance();
        }

        $transcript = collect($conversation->messages ?? [])
            ->take(-AssistantConversation::CONTEXT_TURNS)
            ->map(fn ($turn) => ($turn['role'] === 'user' ? 'Student' : 'Assistant').': '.trim($turn['text']))
            ->implode("\n");

        if ($transcript !== '') {
            $context .= "\n\nConversation so far:\n".$transcript;
        }

        if (! AiUsageGuard::allow($request->user())) {
            return AiUsageGuard::limitedResponse();
        }

        try {
            $answer = $ai->answerQuestion($context, $message);
        } catch (AiRequestFailedException|AiNotConfiguredException|ConnectionException $e) {
            return AiErrorResponder::respond($e, 'assistant');
        }

        $conversation->addTurn(['role' => 'user', 'text' => $message]);
        $conversation->addTurn(['role' => 'assistant', 'text' => $answer]);
        $conversation->save();

        $payload = [
            'answer' => $answer,
            'conversation_id' => $conversation->id,
            'title' => $conversation->title,
        ];

        // G7 handoff: point at existing /mentors filters — never invent ranking scores.
        if ($suggestion = $this->providerSuggestion($message)) {
            $payload['suggestions'] = [$suggestion];
        }

        return response()->json($payload);
    }

    private function prefsFor(User $user): UserAssistantPreference
    {
        return UserAssistantPreference::firstOrNew(
            ['user_id' => $user->id],
            [
                'personal_context_enabled' => true,
                'wellbeing_suggestions_enabled' => false,
                'wellbeing_consented_at' => null,
            ],
        );
    }

    private function safetyRules(UserAssistantPreference $prefs): string
    {
        $rules = "\n\nHard rules you must follow:"
            ."\n- Never diagnose mental health conditions, prescribe treatment, or claim clinical expertise."
            ."\n- Never invent Talimi mentors, rankings, prices, or availability."
            ."\n- Never book a session for the student; only point them to /mentors or a mentor page so they book themselves."
            ."\n- Private academic context below (if any) is for helping this student only — never mention exporting it to providers or marketplace.";

        if (! $prefs->wellbeingActive()) {
            $rules .= "\n- Do not offer wellbeing, stress, mood, or mental-health advice in this conversation.";
        }

        return $rules;
    }

    /**
     * Compact private context for the model prompt only. Never returned to clients
     * as a marketplace payload and never attached to mentor APIs.
     */
    private function personalContextBlock(User $user): string
    {
        $lines = ['Private academic context (student-only; do not share with providers):'];

        $assignments = StudentAssignment::where('user_id', $user->id)
            ->whereIn('status', ['pending', 'in_progress'])
            ->where(function ($q) {
                $q->whereNull('due_at')->orWhere('due_at', '>=', now()->subDay());
            })
            ->orderByRaw('due_at is null')
            ->orderBy('due_at')
            ->limit(8)
            ->get(['title', 'due_at', 'status']);

        if ($assignments->isNotEmpty()) {
            $lines[] = 'Upcoming assignments:';
            foreach ($assignments as $a) {
                $due = $a->due_at?->toIso8601String() ?? 'no due date';
                $lines[] = "- {$a->title} ({$a->status}, due {$due})";
            }
        }

        $goals = StudentGoal::where('user_id', $user->id)
            ->orderByDesc('updated_at')
            ->limit(5)
            ->get(['title', 'progress', 'target', 'period']);

        if ($goals->isNotEmpty()) {
            $lines[] = 'Goals:';
            foreach ($goals as $g) {
                $lines[] = "- {$g->title}: {$g->progress}/{$g->target} ({$g->period})";
            }
        }

        $events = CalendarEvent::where('user_id', $user->id)
            ->where('starts_at', '>=', now())
            ->orderBy('starts_at')
            ->limit(5)
            ->get(['title', 'starts_at']);

        if ($events->isNotEmpty()) {
            $lines[] = 'Next calendar events:';
            foreach ($events as $e) {
                $lines[] = '- '.$e->title.' at '.$e->starts_at->toIso8601String();
            }
        }

        $sessions = MentorSession::query()
            ->where('student_id', $user->id)
            ->whereIn('status', ['pending', 'upcoming'])
            ->where('scheduled_at', '>=', now())
            ->orderBy('scheduled_at')
            ->limit(5)
            ->get(['topic', 'scheduled_at', 'status', 'type']);

        if ($sessions->isNotEmpty()) {
            $lines[] = 'Upcoming sessions:';
            foreach ($sessions as $s) {
                $topic = $s->topic ?: 'session';
                $lines[] = "- {$topic} ({$s->type}, {$s->status}) at ".$s->scheduled_at?->toIso8601String();
            }
        }

        $reminders = StudentReminder::where('user_id', $user->id)
            ->whereNull('sent_at')
            ->where('remind_at', '>=', now()->subDay())
            ->orderBy('remind_at')
            ->limit(5)
            ->get(['title', 'remind_at']);

        if ($reminders->isNotEmpty()) {
            $lines[] = 'Pending reminders:';
            foreach ($reminders as $r) {
                $lines[] = '- '.$r->title.' at '.$r->remind_at->toIso8601String();
            }
        }

        if (count($lines) === 1) {
            $lines[] = '(No upcoming assignments, goals, events or sessions on file.)';
        }

        return implode("\n", $lines);
    }

    private function wellbeingGuidance(): string
    {
        return <<<'TXT'
Wellbeing mode (consent given; platform flag on): you may offer brief, soft study-balance tips only —
for example short breaks, pacing revision, sleep hygiene for study days, or suggesting the student talk to a trusted person.
Refuse any request for diagnosis, therapy plans, crisis counselling, or medication advice. If the student describes distress,
gently suggest contacting local professional help or campus support and keep the reply short and non-clinical.
TXT;
    }

    /**
     * When the student asks for a tutor/mentor/provider, attach search handoff metadata
     * using the same filter keys as MentorController::index (field / language / q).
     *
     * @return array<string, mixed>|null
     */
    private function providerSuggestion(string $message): ?array
    {
        $lower = mb_strtolower($message);
        $looksLikeProviderAsk = (bool) preg_match(
            '/\b(mentor|tutor|provider|מנטור|מורה|مزود|معلم|مدرس)\b/ui',
            $message,
        ) || str_contains($lower, 'find someone')
            || str_contains($lower, 'help me find');

        if (! $looksLikeProviderAsk) {
            return null;
        }

        $filters = [];

        if (preg_match('/\b(?:in|for|about)\s+([A-Za-z][A-Za-z\s]{1,40})/u', $message, $m)) {
            $field = trim($m[1], " \t\n\r\0\x0B.,!?");
            if ($field !== '' && ! preg_match('/\b(me|someone|a|an|the|provider|mentor|tutor)\b/i', $field)) {
                // `q` is a substring search; `field` on the API is an exact match and would often return nothing.
                $filters['q'] = mb_substr($field, 0, 80);
            }
        }

        foreach (['english' => 'English', 'arabic' => 'Arabic', 'hebrew' => 'Hebrew'] as $needle => $label) {
            if (str_contains($lower, $needle)) {
                $filters['language'] = $label;
                break;
            }
        }

        $query = http_build_query($filters);
        $href = '/mentors'.($query !== '' ? '?'.$query : '');

        // Deep-link to a concrete public provider only when the student named one exactly.
        $bookHref = null;
        $profileHref = null;
        $profiles = MentorProfile::query()->with('user:id,name')->publiclyVisible()->limit(200)->get();
        foreach ($profiles as $profile) {
            $name = mb_strtolower(trim((string) $profile->user?->name));
            if ($name !== '' && mb_strlen($name) >= 4 && str_contains($lower, $name)) {
                $profileHref = '/mentors/'.rawurlencode((string) $profile->slug);
                // Booking happens on the profile page by the student's own action.
                $bookHref = $profileHref;
                $href = $profileHref;
                break;
            }
        }

        return [
            'type' => 'provider_search',
            'label' => 'Browse service providers',
            'href' => $href,
            'filters' => (object) $filters,
            // Optional deep-link slot — only set when the UI already has a concrete mentor page.
            'book_href' => $bookHref,
            'note' => 'Opens the existing providers list with filters. Booking requires an explicit action on the booking UI.',
        ];
    }

    /** @return array<string, mixed> */
    private function row(AssistantConversation $conversation): array
    {
        return [
            'id' => $conversation->id,
            'title' => $conversation->title,
            'locale' => $conversation->locale,
            'messages' => array_values(array_map(
                fn (array $turn) => ['role' => $turn['role'], 'text' => $turn['text'], 'at' => $turn['at'] ?? null],
                $conversation->messages ?? [],
            )),
            'updated_at' => $conversation->updated_at?->toIso8601String(),
        ];
    }

    private function guide(string $role, string $name, ?string $page, string $locale = 'en'): string
    {
        $common = <<<'TXT'
You are the Talimi Assistant, the built-in help for the Talimi study platform. Answer questions about how to use Talimi, and give short, friendly, practical study advice. If a question is about something Talimi cannot do, say so plainly. When it helps, name the exact screen the person should open.

Talimi screens for students:
- Dashboard (/dashboard): study streak, weekly goal, recent summaries, courses, subscription usage.
- Recordings (/record): record a live lecture or upload audio, video or PDF. Talimi transcribes it and writes an AI summary, then creates a flashcard deck.
- Summaries (/summaries): read, edit, move to a course or folder, share a link, export PDF, ask the AI about a passage.
- WhatsApp summaries (/whatsapp-summaries): coming soon and NOT available yet. Nothing is delivered to WhatsApp today; if asked, say it is planned and point to /summaries for reading summaries.
- My books (/books): upload a book and summarize chapters.
- Study tools (/study): flashcards with spaced repetition, quizzes generated from a summary, glossary.
- Planner (/planner): assignments, study goals, reminders, and assistant privacy preferences.
- Community (/community): forum threads with other students.
- Service providers (/mentors): browse tutors and mentors, book a session (/booking), see my sessions (/sessions), message them (/messages).
- Calendar (/calendar): sessions and Google Calendar sync.
- Google Drive (/drive): import files from Drive.
- Profile (/profile): name, college, major, email language. The app language (English, Arabic, Hebrew) is changed from the globe icon in the top bar.
- Subscription (/pricing): plans and monthly upload limits.
- The weekly goal is set by clicking the goal badge on the dashboard. The streak counts days with any study activity: reviewing flashcards, finishing a quiz, or getting a lecture summarized.
- To report a bug, open the assistant and choose "Report a problem".
TXT;

        $roleNote = match ($role) {
            'mentor' => "\nThe person is a service provider. Provider screens: /mentor (overview), /mentor/sessions, /mentor/students, /mentor/messages, /mentor/reviews, /mentor/earnings, /mentor/profile, /mentor/settings (availability).",
            'admin' => "\nThe person is a platform administrator. Admin screens live under /admin (users, providers, orders, summaries, processing, reviews, feedbacks, colleges, majors, blog, community, assistant bot).",
            default => '',
        };

        $pageNote = $page ? "\nThe person is currently on the page: {$page}." : '';

        // The panel is a narrow chat bubble that renders plain text, so the
        // answer has to read well without markdown, and Hebrew or Arabic must
        // be written as natural right-to-left prose.
        $language = self::LANGUAGE_NAMES[$locale] ?? 'English';
        $styleNote = "\nWriting rules: reply in the language the person writes in; if unclear, use {$language}. "
            .'Write natural, fluent Hebrew or Arabic when answering in those languages. '
            ."Keep answers short: plain sentences, short paragraphs, and simple '-' bullet lists when listing steps. "
            .'Never use markdown headings, tables, code blocks or numbered headers.';

        return $common.$roleNote."\nThe person's name is {$name}.".$pageNote.$styleNote;
    }
}
