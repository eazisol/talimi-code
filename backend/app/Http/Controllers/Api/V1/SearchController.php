<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Flashcard;
use App\Models\FolderItem;
use App\Models\ForumThread;
use App\Models\MentorProfile;
use App\Models\MentorSession;
use App\Models\Summary;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Top-bar search across everything the signed-in student owns: summaries (by
 * title and by what is written inside them), courses, folders and the
 * highlights saved in them, books, decks and their cards, quizzes, glossary
 * terms and booked sessions.
 */
class SearchController extends Controller
{
    private const PER_GROUP = 5;

    /** Characters of summary text shown around a match. */
    private const SNIPPET = 90;

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $q = mb_substr(trim((string) $request->query('q', '')), 0, 100);

        $empty = [
            'summaries' => [], 'courses' => [], 'folders' => [], 'highlights' => [], 'books' => [],
            'decks' => [], 'flashcards' => [], 'quizzes' => [], 'glossary' => [], 'sessions' => [],
            'threads' => [], 'providers' => [],
        ];

        if ($q === '') {
            return response()->json(['query' => ''] + $empty);
        }

        // Escape LIKE wildcards so a "%" in the query cannot widen the match.
        $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q).'%';

        $summaries = Summary::query()
            ->whereHas('lecture', fn ($l) => $l->where('user_id', $user->id))
            ->where(fn ($s) => $s->where('title', 'like', $like)->orWhere('content_markdown', 'like', $like))
            ->with('lecture.course')
            ->latest('id')
            ->limit(self::PER_GROUP)
            ->get()
            ->map(fn (Summary $s) => [
                'id' => $s->id,
                'title' => $s->title,
                'course' => $s->lecture?->course?->name,
                // Where the words were found when the title itself did not match.
                'snippet' => Str::contains(Str::lower($s->title), Str::lower($q))
                    ? null
                    : $this->snippet((string) $s->content_markdown, $q),
            ])
            ->values();

        $courses = $user->courses()
            ->where('name', 'like', $like)
            ->orderBy('name')
            ->limit(self::PER_GROUP)
            ->get(['id', 'name', 'color'])
            ->values();

        $folders = $user->folders()
            ->where('name', 'like', $like)
            ->withCount('items')
            ->orderBy('name')
            ->limit(self::PER_GROUP)
            ->get()
            ->map(fn ($f) => ['id' => $f->id, 'name' => $f->name, 'color' => $f->color, 'items_count' => (int) $f->items_count])
            ->values();

        $highlights = FolderItem::query()
            ->whereHas('folder', fn ($f) => $f->where('user_id', $user->id))
            ->where('text', 'like', $like)
            ->with('folder:id,name')
            ->latest('id')
            ->limit(self::PER_GROUP)
            ->get()
            ->map(fn (FolderItem $i) => [
                'id' => $i->id,
                'folder_id' => $i->folder_id,
                'folder' => $i->folder?->name,
                'text' => $this->snippet((string) $i->text, $q),
                'source' => $i->source,
            ])
            ->values();

        $books = $user->books()
            ->where(fn ($b) => $b->where('title', 'like', $like)->orWhere('author', 'like', $like))
            ->latest('id')
            ->limit(self::PER_GROUP)
            ->get(['id', 'title', 'author'])
            ->values();

        $decks = $user->flashcardDecks()
            ->where('name', 'like', $like)
            ->withCount('flashcards')
            ->latest('id')
            ->limit(self::PER_GROUP)
            ->get()
            ->map(fn ($d) => ['id' => $d->id, 'name' => $d->name, 'cards_count' => (int) $d->flashcards_count])
            ->values();

        $flashcards = Flashcard::query()
            ->whereHas('deck', fn ($d) => $d->where('user_id', $user->id))
            ->where(fn ($c) => $c->where('front', 'like', $like)->orWhere('back', 'like', $like))
            ->with('deck:id,name')
            ->latest('id')
            ->limit(self::PER_GROUP)
            ->get()
            ->map(fn (Flashcard $c) => [
                'id' => $c->id,
                'deck_id' => $c->deck_id,
                'deck' => $c->deck?->name,
                'front' => $this->snippet((string) $c->front, $q),
            ])
            ->values();

        $quizzes = $user->quizzes()
            ->where('title', 'like', $like)
            ->latest('id')
            ->limit(self::PER_GROUP)
            ->get(['id', 'title', 'summary_id'])
            ->values();

        $glossary = $user->glossaryTerms()
            ->where(fn ($g) => $g->where('term', 'like', $like)->orWhere('definition', 'like', $like))
            ->latest('id')
            ->limit(self::PER_GROUP)
            ->get()
            ->map(fn ($g) => [
                'id' => $g->id,
                'term' => $g->term,
                'definition' => $this->snippet((string) $g->definition, $q),
                'summary_id' => $g->summary_id,
            ])
            ->values();

        $sessions = MentorSession::query()
            ->where(fn ($s) => $s->where('student_id', $user->id)->orWhere('mentor_id', $user->id))
            ->where(fn ($s) => $s->where('topic', 'like', $like)->orWhere('note', 'like', $like))
            ->with(['mentor:id,name', 'student:id,name'])
            ->latest('scheduled_at')
            ->limit(self::PER_GROUP)
            ->get()
            ->map(fn (MentorSession $s) => [
                'id' => $s->id,
                'topic' => $s->topic,
                'status' => $s->status,
                'scheduled_at' => $s->scheduled_at,
                'with' => ($s->mentor_id === $user->id ? $s->student?->name : $s->mentor?->name),
            ])
            ->values();

        // Community threads and the provider marketplace are shared content, so
        // these two groups are public rather than owner-scoped.
        $threads = ForumThread::query()
            ->where('status', 'published')
            ->where(fn ($t) => $t->where('title', 'like', $like)->orWhere('body', 'like', $like))
            ->withCount('replies')
            ->latest('created_at')
            ->limit(self::PER_GROUP)
            ->get()
            ->map(fn (ForumThread $t) => [
                'id' => $t->id,
                'title' => $t->title,
                'category' => $t->category,
                'replies_count' => (int) $t->replies_count,
            ])
            ->values();

        $providers = MentorProfile::query()
            ->with('user:id,name')
            ->where('verification_status', 'approved')
            ->where('is_listed', true)
            ->where(fn ($m) => $m->where('profession', 'like', $like)
                ->orWhere('field', 'like', $like)
                ->orWhereHas('user', fn ($u) => $u->where('name', 'like', $like)))
            ->orderByDesc('rating_avg')
            ->limit(self::PER_GROUP)
            ->get()
            ->map(fn (MentorProfile $m) => [
                'id' => $m->id,
                'slug' => $m->slug,
                'name' => $m->user?->name,
                'profession' => $m->profession,
                'field' => $m->field,
            ])
            ->values();

        return response()->json([
            'query' => $q,
            'summaries' => $summaries,
            'courses' => $courses,
            'folders' => $folders,
            'highlights' => $highlights,
            'books' => $books,
            'decks' => $decks,
            'flashcards' => $flashcards,
            'quizzes' => $quizzes,
            'glossary' => $glossary,
            'sessions' => $sessions,
            'threads' => $threads,
            'providers' => $providers,
        ]);
    }

    /** A short window of text around the first match, so the hit shows *where* it matched. */
    private function snippet(string $text, string $q): string
    {
        // Plain prose only: drop HTML and the markdown markers summaries are written with.
        $text = strip_tags($text);
        $text = preg_replace('/^\s{0,3}(#{1,6}\s+|[-*+]\s+|\d+[.)]\s+|>\s?)/mu', '', $text) ?? $text;
        $text = preg_replace('/[*_`~]+/u', '', $text) ?? $text;
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '');
        $pos = mb_stripos($text, $q);

        if ($pos === false) {
            return mb_substr($text, 0, self::SNIPPET).(mb_strlen($text) > self::SNIPPET ? '…' : '');
        }

        $start = max(0, $pos - intdiv(self::SNIPPET, 2));
        $window = mb_substr($text, $start, self::SNIPPET + mb_strlen($q));

        return ($start > 0 ? '…' : '').$window.($start + mb_strlen($window) < mb_strlen($text) ? '…' : '');
    }
}
