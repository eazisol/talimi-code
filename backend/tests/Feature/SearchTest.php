<?php

namespace Tests\Feature;

use App\Models\Book;
use App\Models\Course;
use App\Models\Flashcard;
use App\Models\FlashcardDeck;
use App\Models\Folder;
use App\Models\FolderItem;
use App\Models\ForumThread;
use App\Models\GlossaryTerm;
use App\Models\Lecture;
use App\Models\MentorProfile;
use App\Models\MentorSession;
use App\Models\Quiz;
use App\Models\Summary;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SearchTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(string $email): User
    {
        return User::create(['name' => 'Test', 'email' => $email, 'password' => 'password']);
    }

    private function seedContent(User $user, string $tag): void
    {
        $course = Course::create(['user_id' => $user->id, 'name' => "Biology {$tag}"]);
        $lecture = Lecture::create([
            'user_id' => $user->id, 'course_id' => $course->id, 'title' => "Cells {$tag}", 'lecture_no' => 1,
            'language' => 'en', 'audio_path' => 'a.mp3', 'audio_mime' => 'audio/mpeg', 'audio_size' => 1, 'status' => 'ready',
        ]);
        Summary::create(['lecture_id' => $lecture->id, 'title' => "Cells {$tag}", 'content_markdown' => '#', 'transcript' => '', 'language' => 'en', 'tokens_used' => 0, 'model' => 'test']);
        Book::create(['user_id' => $user->id, 'course_id' => $course->id, 'title' => "Bio book {$tag}", 'file_path' => 'b.pdf', 'file_size' => 1, 'mime' => 'application/pdf']);
        FlashcardDeck::create(['user_id' => $user->id, 'course_id' => $course->id, 'name' => "Bio deck {$tag}"]);
    }

    public function test_search_returns_grouped_results_scoped_to_the_user(): void
    {
        $me = $this->makeUser('me@example.com');
        $other = $this->makeUser('other@example.com');
        $this->seedContent($me, 'mine');
        $this->seedContent($other, 'theirs');

        $response = $this->actingAs($me)->getJson('/api/v1/search?q=bio')->assertOk();

        $response->assertJsonCount(1, 'courses')
            ->assertJsonPath('courses.0.name', 'Biology mine')
            ->assertJsonCount(1, 'books')
            ->assertJsonPath('books.0.title', 'Bio book mine')
            ->assertJsonCount(1, 'decks')
            ->assertJsonPath('decks.0.name', 'Bio deck mine')
            ->assertJsonCount(0, 'summaries');

        $this->actingAs($me)->getJson('/api/v1/search?q=cells')
            ->assertOk()
            ->assertJsonCount(1, 'summaries')
            ->assertJsonPath('summaries.0.title', 'Cells mine')
            ->assertJsonPath('summaries.0.course', 'Biology mine');
    }

    public function test_blank_and_wildcard_queries_do_not_leak_everything(): void
    {
        $me = $this->makeUser('me@example.com');
        $this->seedContent($me, 'mine');

        $this->actingAs($me)->getJson('/api/v1/search?q=')->assertOk()->assertJsonCount(0, 'courses');
        $this->actingAs($me)->getJson('/api/v1/search?q=%25')->assertOk()->assertJsonCount(0, 'courses');
    }

    public function test_search_covers_folders_highlights_cards_quizzes_glossary_and_sessions(): void
    {
        $me = $this->makeUser('me@example.com');
        $this->seedContent($me, 'mine');

        $folder = Folder::create(['user_id' => $me->id, 'name' => 'Exam prep']);
        FolderItem::create(['folder_id' => $folder->id, 'text' => 'Mitochondria produce ATP through respiration', 'source' => 'Cells mine']);

        $deck = FlashcardDeck::where('user_id', $me->id)->first();
        Flashcard::create(['deck_id' => $deck->id, 'front' => 'What is osmosis?', 'back' => 'Water crossing a membrane']);

        Quiz::create(['user_id' => $me->id, 'title' => 'Genetics quiz', 'status' => Quiz::STATUS_READY]);
        GlossaryTerm::create(['user_id' => $me->id, 'term' => 'Enzyme', 'definition' => 'A protein that speeds up a reaction']);

        $mentor = $this->makeUser('mentor@example.com');
        $profile = MentorProfile::create(['user_id' => $mentor->id, 'slug' => 'mentor-'.$mentor->id, 'timezone' => 'UTC']);
        MentorSession::create([
            'mentor_profile_id' => $profile->id, 'mentor_id' => $mentor->id, 'student_id' => $me->id,
            'type' => 'zoom', 'status' => 'upcoming', 'scheduled_at' => now()->addDay(), 'duration_minutes' => 30,
            'timezone' => 'UTC', 'topic' => 'Photosynthesis walkthrough',
        ]);

        $search = fn (string $q) => $this->actingAs($me)->getJson('/api/v1/search?q='.urlencode($q))->assertOk();

        $search('exam prep')->assertJsonCount(1, 'folders')->assertJsonPath('folders.0.items_count', 1);
        $search('mitochondria')->assertJsonCount(1, 'highlights')->assertJsonPath('highlights.0.folder', 'Exam prep');
        $search('osmosis')->assertJsonCount(1, 'flashcards')->assertJsonPath('flashcards.0.deck_id', $deck->id);
        $search('genetics')->assertJsonCount(1, 'quizzes');
        $search('speeds up')->assertJsonCount(1, 'glossary')->assertJsonPath('glossary.0.term', 'Enzyme');
        $search('photosynthesis')->assertJsonCount(1, 'sessions')->assertJsonPath('sessions.0.with', $mentor->name);
    }

    public function test_search_looks_inside_summary_text_and_shows_where_it_matched(): void
    {
        $me = $this->makeUser('me@example.com');
        $course = Course::create(['user_id' => $me->id, 'name' => 'History']);
        $lecture = Lecture::create([
            'user_id' => $me->id, 'course_id' => $course->id, 'title' => 'Lecture 3', 'lecture_no' => 3,
            'language' => 'en', 'audio_path' => 'a.mp3', 'audio_mime' => 'audio/mpeg', 'audio_size' => 1, 'status' => 'ready',
        ]);
        Summary::create([
            'lecture_id' => $lecture->id, 'title' => 'Lecture 3',
            'content_markdown' => "# Notes\n\nThe Treaty of Westphalia in 1648 ended the Thirty Years' War.",
            'transcript' => '', 'language' => 'en', 'tokens_used' => 0, 'model' => 'test',
        ]);

        $this->actingAs($me)->getJson('/api/v1/search?q=westphalia')
            ->assertOk()
            ->assertJsonCount(1, 'summaries')
            ->assertJsonPath('summaries.0.title', 'Lecture 3');

        $snippet = $this->actingAs($me)->getJson('/api/v1/search?q=westphalia')->json('summaries.0.snippet');
        $this->assertStringContainsString('Westphalia', $snippet);
        $this->assertStringNotContainsString('#', $snippet);
    }

    public function test_search_covers_public_threads_and_listed_providers(): void
    {
        $me = $this->makeUser('me@example.com');
        $author = $this->makeUser('author@example.com');
        ForumThread::create(['user_id' => $author->id, 'title' => 'Tips for the anatomy final', 'body' => 'Share yours', 'status' => 'published']);
        ForumThread::create(['user_id' => $author->id, 'title' => 'Hidden anatomy rant', 'body' => '', 'status' => 'hidden']);

        $mentor = User::create(['name' => 'Dana Levi', 'email' => 'dana@example.com', 'password' => 'password', 'role' => 'mentor']);
        MentorProfile::create(['user_id' => $mentor->id, 'slug' => 'dana', 'profession' => 'Anatomy tutor', 'verification_status' => 'approved', 'is_listed' => true, 'timezone' => 'UTC']);
        $pending = User::create(['name' => 'Pending Person', 'email' => 'p@example.com', 'password' => 'password', 'role' => 'mentor']);
        MentorProfile::create(['user_id' => $pending->id, 'slug' => 'pending', 'profession' => 'Anatomy coach', 'verification_status' => 'pending', 'is_listed' => false, 'timezone' => 'UTC']);

        $result = $this->actingAs($me)->getJson('/api/v1/search?q=anatomy')->assertOk();

        $result->assertJsonCount(1, 'threads')->assertJsonPath('threads.0.title', 'Tips for the anatomy final');
        $result->assertJsonCount(1, 'providers')->assertJsonPath('providers.0.name', 'Dana Levi');
    }

    public function test_search_requires_authentication(): void
    {
        $this->getJson('/api/v1/search?q=bio')->assertUnauthorized();
    }
}
