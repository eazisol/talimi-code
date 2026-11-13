<?php

namespace Tests\Feature;

use App\Models\Book;
use App\Models\Course;
use App\Models\Flashcard;
use App\Models\FlashcardDeck;
use App\Models\Folder;
use App\Models\Lecture;
use App\Models\Summary;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/** Batch 5 agent H: public sharing, signed book download, delete semantics, SRS flow. */
class B5StudyTest extends TestCase
{
    use RefreshDatabase;

    private User $alice;

    private User $bob;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('private');
        config(['app.frontend_url' => 'http://localhost:8588']);
        $this->alice = User::create(['name' => 'Alice', 'email' => 'alice@example.com', 'password' => 'password']);
        $this->bob = User::create(['name' => 'Bob', 'email' => 'bob@example.com', 'password' => 'password']);
    }

    private function summary(User $user, array $over = []): Summary
    {
        $course = Course::create(['user_id' => $user->id, 'name' => 'Course']);
        $lecture = Lecture::create([
            'user_id' => $user->id, 'course_id' => $course->id, 'title' => 'L', 'lecture_no' => 1,
            'audio_path' => 'a.mp3', 'audio_mime' => 'audio/mpeg', 'audio_size' => 1,
        ]);

        return Summary::create(array_merge([
            'lecture_id' => $lecture->id, 'title' => 'Shared notes', 'content_markdown' => '# Hi',
            'content_html' => '<p>Hello</p>', 'language' => 'ar', 'model' => 't',
        ], $over));
    }

    // ---- sharing ----

    public function test_share_returns_frontend_url_and_public_token_endpoint_works(): void
    {
        $s = $this->summary($this->alice);
        $res = $this->actingAs($this->alice)->postJson("/api/v1/summaries/{$s->id}/share")->assertOk();
        $token = $res->json('share_token');
        $this->assertSame("http://localhost:8588/share/{$token}", $res->json('share_url'));
        $this->assertStringContainsString("/api/v1/public/summaries/{$s->id}?token={$token}", $res->json('api_url'));

        $this->app['auth']->forgetGuards();
        $pub = $this->getJson("/api/v1/public/shared/{$token}")->assertOk();
        $pub->assertJsonPath('title', 'Shared notes')->assertJsonPath('language', 'ar');
        $pub->assertJsonMissingPath('user')->assertJsonMissingPath('email');
        $this->assertStringNotContainsString('alice@example.com', $pub->getContent());

        // legacy API URL keeps working
        $this->getJson("/api/v1/public/summaries/{$s->id}?token={$token}")->assertOk();
    }

    public function test_unknown_token_is_404(): void
    {
        $this->getJson('/api/v1/public/shared/nope')->assertNotFound();
    }

    public function test_revoked_token_is_404_on_both_urls(): void
    {
        $s = $this->summary($this->alice);
        $token = $this->actingAs($this->alice)->postJson("/api/v1/summaries/{$s->id}/share")->json('share_token');
        $this->actingAs($this->alice)->deleteJson("/api/v1/summaries/{$s->id}/share")->assertOk()->assertJsonPath('revoked', 1);
        $this->app['auth']->forgetGuards();
        $this->getJson("/api/v1/public/shared/{$token}")->assertNotFound();
        $this->getJson("/api/v1/public/summaries/{$s->id}?token={$token}")->assertNotFound();
    }

    public function test_expired_token_is_404(): void
    {
        $s = $this->summary($this->alice);
        $s->shares()->create(['token' => 'expiredtoken', 'expires_at' => now()->subMinute()]);
        $this->getJson('/api/v1/public/shared/expiredtoken')->assertNotFound();
    }

    public function test_other_user_cannot_create_or_revoke_and_guest_is_401(): void
    {
        $s = $this->summary($this->alice);
        $this->actingAs($this->bob)->postJson("/api/v1/summaries/{$s->id}/share")->assertNotFound();
        $token = $this->actingAs($this->alice)->postJson("/api/v1/summaries/{$s->id}/share")->json('share_token');
        $this->actingAs($this->bob)->deleteJson("/api/v1/summaries/{$s->id}/share")->assertNotFound();
        $this->app['auth']->forgetGuards();
        $this->getJson("/api/v1/public/shared/{$token}")->assertOk();
        $this->deleteJson("/api/v1/summaries/{$s->id}/share")->assertUnauthorized();
    }

    public function test_script_markup_is_stripped_from_shared_html(): void
    {
        $s = $this->summary($this->alice, ['content_html' => '<p onclick="x()">ok</p><script>alert(1)</script><img src=x onerror=alert(2)>']);
        $s->shares()->create(['token' => 'xsstoken']);
        $body = $this->getJson('/api/v1/public/shared/xsstoken')->assertOk()->json('content_html');
        $this->assertStringNotContainsString('<script', $body);
        $this->assertStringNotContainsString('onerror', $body);
        $this->assertStringNotContainsString('onclick', $body);
    }

    // ---- books ----

    private function book(User $user, string $path = 'books/b.pdf', string $content = '%PDF-1.4 test'): Book
    {
        Storage::disk('private')->put($path, $content);

        return Book::create(['user_id' => $user->id, 'title' => 'My Book', 'file_path' => $path, 'file_size' => strlen($content), 'mime' => 'application/pdf']);
    }

    public function test_signed_download_flow(): void
    {
        $book = $this->book($this->alice);
        // The faked disk advertises its own temporary URLs, so sign the streaming route directly.
        $this->actingAs($this->alice)->getJson("/api/v1/books/{$book->id}/download")->assertOk()->assertJsonStructure(['download_url']);
        $url = URL::temporarySignedRoute('books.file', now()->addMinutes(30), ['id' => $book->id]);
        $this->app['auth']->forgetGuards();
        $this->get($url)->assertOk()->assertDownload('my-book.pdf');
        // tampered signature
        $this->get($url.'x')->assertForbidden();
        // changing the id (another book) invalidates the signature
        $other = $this->book($this->bob, 'books/o.pdf');
        $this->get(str_replace("/books/{$book->id}/file", "/books/{$other->id}/file", $url))->assertForbidden();
        // unsigned
        $this->get("/api/v1/books/{$book->id}/file")->assertForbidden();
    }

    public function test_expired_signed_url_is_rejected_and_other_user_cannot_request_one(): void
    {
        $book = $this->book($this->alice);
        $expired = URL::temporarySignedRoute('books.file', now()->subMinute(), ['id' => $book->id]);
        $this->get($expired)->assertForbidden();
        $this->actingAs($this->bob)->getJson("/api/v1/books/{$book->id}/download")->assertNotFound();
        $this->app['auth']->forgetGuards();
        $this->getJson("/api/v1/books/{$book->id}/download")->assertUnauthorized();
    }

    public function test_download_of_missing_file_is_404_json(): void
    {
        $book = Book::create(['user_id' => $this->alice->id, 'title' => 'Gone', 'file_path' => 'books/gone.pdf', 'file_size' => 1, 'mime' => 'application/pdf']);
        $this->actingAs($this->alice)->getJson("/api/v1/books/{$book->id}/download")->assertNotFound()->assertJsonPath('code', 'FILE_NOT_FOUND');
    }

    public function test_upload_validation_rejects_wrong_type_and_oversize_and_accepts_epub(): void
    {
        $a = $this->actingAs($this->alice);
        $a->postJson('/api/v1/books', ['title' => 'x', 'file' => UploadedFile::fake()->create('a.docx', 10)])->assertStatus(422)->assertJsonValidationErrors('file');
        $a->postJson('/api/v1/books', ['title' => 'x', 'file' => UploadedFile::fake()->create('big.pdf', 102401, 'application/pdf')])->assertStatus(422)->assertJsonValidationErrors('file');
        $a->postJson('/api/v1/books', ['title' => 'x'])->assertStatus(422)->assertJsonValidationErrors('file');
        $a->postJson('/api/v1/books', ['file' => UploadedFile::fake()->create('a.pdf', 10, 'application/pdf')])->assertStatus(422)->assertJsonValidationErrors('title');
        $a->postJson('/api/v1/books', ['title' => 'epub', 'file' => UploadedFile::fake()->create('a.epub', 10, 'application/epub+zip')])->assertCreated();
    }

    public function test_deleting_book_removes_file_keeps_lectures_and_summary_link_lists_only_book_summaries(): void
    {
        $book = $this->book($this->alice);
        $s = $this->summary($this->alice);
        $s->lecture->update(['book_id' => $book->id]);
        $this->actingAs($this->alice)->getJson("/api/v1/books/{$book->id}/summaries")->assertOk()->assertJsonCount(1, 'data');
        $this->actingAs($this->bob)->getJson("/api/v1/books/{$book->id}/summaries")->assertNotFound();
        $this->actingAs($this->bob)->deleteJson("/api/v1/books/{$book->id}")->assertNotFound();
        $this->actingAs($this->alice)->deleteJson("/api/v1/books/{$book->id}")->assertOk();
        Storage::disk('private')->assertMissing('books/b.pdf');
        $this->assertNull($s->lecture->fresh()->book_id);
        $this->assertNotNull(Summary::find($s->id));
    }

    // ---- courses / folders ----

    public function test_course_delete_semantics_and_cross_user(): void
    {
        $s = $this->summary($this->alice);
        $course = $s->lecture->course;
        $book = $this->book($this->alice);
        $book->update(['course_id' => $course->id]);
        $deck = FlashcardDeck::create(['user_id' => $this->alice->id, 'course_id' => $course->id, 'name' => 'D']);

        $this->actingAs($this->bob)->deleteJson("/api/v1/courses/{$course->id}")->assertNotFound();
        $this->actingAs($this->bob)->putJson("/api/v1/courses/{$course->id}", ['name' => 'Hacked'])->assertNotFound();
        $this->actingAs($this->alice)->putJson("/api/v1/courses/{$course->id}", ['name' => 'Renamed', 'color' => '#ff0000'])->assertOk();
        $this->assertSame('Renamed', $course->fresh()->name);

        $this->actingAs($this->alice)->deleteJson("/api/v1/courses/{$course->id}")->assertOk();
        // books, decks, lectures and summaries all survive, detached (the UI promises "kept but unassigned")
        $this->assertNull($book->fresh()->course_id);
        $this->assertNull($deck->fresh()->course_id);
        $this->assertNull(Lecture::find($s->lecture_id)->course_id);
        $this->assertNotNull(Summary::find($s->id));
        $this->actingAs($this->alice)->getJson('/api/v1/courses')->assertOk();
        $this->actingAs($this->alice)->getJson('/api/v1/books')->assertOk();
        $this->actingAs($this->alice)->getJson('/api/v1/dashboard')->assertOk()->assertJsonPath('recent_summaries.0.course', null);
        $this->actingAs($this->alice)->getJson('/api/v1/lectures')->assertOk();
        $this->actingAs($this->alice)->getJson('/api/v1/summaries')->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_folder_delete_keeps_summaries_and_is_owner_scoped(): void
    {
        $s = $this->summary($this->alice);
        $f = Folder::create(['user_id' => $this->alice->id, 'name' => 'F']);
        $this->actingAs($this->alice)->postJson("/api/v1/folders/{$f->id}/items", ['summary_id' => $s->id, 'text' => 'note'])->assertSuccessful();
        $this->actingAs($this->bob)->deleteJson("/api/v1/folders/{$f->id}")->assertNotFound();
        $this->actingAs($this->bob)->putJson("/api/v1/folders/{$f->id}", ['name' => 'x'])->assertNotFound();
        $this->actingAs($this->alice)->putJson("/api/v1/folders/{$f->id}", ['name' => 'Renamed'])->assertOk();
        $this->actingAs($this->alice)->deleteJson("/api/v1/folders/{$f->id}")->assertOk();
        $this->assertNotNull(Summary::find($s->id));
        $this->actingAs($this->alice)->getJson('/api/v1/folders')->assertOk()->assertJsonCount(0, 'data');
    }

    // ---- flashcards / study ----

    public function test_srs_review_flow_schedules_next_due_and_updates_stats(): void
    {
        $deck = FlashcardDeck::create(['user_id' => $this->alice->id, 'name' => 'D']);
        $card = $deck->flashcards()->create(['front' => 'Q', 'back' => 'A']);
        $a = $this->actingAs($this->alice);

        $a->getJson('/api/v1/study/due')->assertOk()->assertJsonCount(1, 'data');
        $a->getJson('/api/v1/study/stats')->assertOk()->assertJsonPath('data.due', 1)->assertJsonPath('data.total', 1);

        $a->postJson("/api/v1/study/cards/{$card->id}/review", ['grade' => 4])->assertOk()
            ->assertJsonPath('data.repetitions', 1)->assertJsonPath('data.interval_days', 1);
        $a->getJson('/api/v1/study/due')->assertJsonCount(0, 'data');
        $a->getJson('/api/v1/study/stats')->assertJsonPath('data.due', 0)->assertJsonPath('data.reviewed_today', 1);

        // "again" resets and is due right away
        $a->postJson("/api/v1/study/cards/{$card->id}/review", ['grade' => 0])->assertOk()->assertJsonPath('data.repetitions', 0);
        $a->getJson('/api/v1/study/due')->assertJsonCount(1, 'data');

        $a->postJson("/api/v1/study/cards/{$card->id}/review", ['grade' => 9])->assertStatus(422);
        $a->postJson("/api/v1/study/cards/{$card->id}/review", [])->assertStatus(422);
    }

    public function test_study_is_isolated_between_users_and_requires_auth(): void
    {
        $deck = FlashcardDeck::create(['user_id' => $this->alice->id, 'name' => 'D']);
        $card = $deck->flashcards()->create(['front' => 'Q', 'back' => 'A']);
        $this->actingAs($this->bob)->postJson("/api/v1/study/cards/{$card->id}/review", ['grade' => 4])->assertNotFound();
        $this->actingAs($this->bob)->getJson('/api/v1/study/due')->assertJsonCount(0, 'data');
        $this->actingAs($this->bob)->putJson("/api/v1/cards/{$card->id}", ['front' => 'x'])->assertNotFound();
        $this->actingAs($this->bob)->deleteJson("/api/v1/cards/{$card->id}")->assertNotFound();
        $this->actingAs($this->bob)->postJson("/api/v1/decks/{$deck->id}/cards", ['front' => 'a', 'back' => 'b'])->assertNotFound();
        $this->actingAs($this->bob)->deleteJson("/api/v1/decks/{$deck->id}")->assertNotFound();
        $this->app['auth']->forgetGuards();
        $this->getJson('/api/v1/study/due')->assertUnauthorized();
        $this->postJson("/api/v1/study/cards/{$card->id}/review", ['grade' => 4])->assertUnauthorized();
    }

    public function test_card_partial_put_and_deck_delete_cascades_cards(): void
    {
        $deck = FlashcardDeck::create(['user_id' => $this->alice->id, 'name' => 'D']);
        $card = $deck->flashcards()->create(['front' => 'Q', 'back' => 'A']);
        $a = $this->actingAs($this->alice);
        $a->putJson("/api/v1/cards/{$card->id}", ['front' => 'Q2'])->assertOk();
        $this->assertSame(['Q2', 'A'], [$card->fresh()->front, $card->fresh()->back]);
        $a->putJson("/api/v1/cards/{$card->id}", [])->assertStatus(422);
        $a->deleteJson("/api/v1/decks/{$deck->id}")->assertSuccessful();
        $this->assertNull(Flashcard::find($card->id));
    }
}
