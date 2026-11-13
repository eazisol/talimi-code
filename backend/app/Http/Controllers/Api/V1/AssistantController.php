<?php

namespace App\Http\Controllers\Api\V1;

use App\Exceptions\AiRateLimitedException;
use App\Exceptions\AiRequestFailedException;
use App\Http\Controllers\Controller;
use App\Models\AssistantConversation;
use App\Services\AiService;
use App\Services\AiUsageGuard;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Free-text chat for the in-app assistant. The model answers from a short
 * product guide plus the recent turns of the saved conversation, so it can
 * point students at the right screen instead of guessing.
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
        } catch (AiRateLimitedException) {
            return response()->json([
                'message' => 'The assistant is busy right now. Please try again in a moment.',
                'code' => 'AI_RATE_LIMITED',
            ], 429);
        } catch (AiRequestFailedException|ConnectionException) {
            return response()->json([
                'message' => 'The assistant could not answer. Please try again.',
                'code' => 'AI_GENERATION_FAILED',
            ], 502);
        }

        $conversation->addTurn(['role' => 'user', 'text' => $message]);
        $conversation->addTurn(['role' => 'assistant', 'text' => $answer]);
        $conversation->save();

        return response()->json([
            'answer' => $answer,
            'conversation_id' => $conversation->id,
            'title' => $conversation->title,
        ]);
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
