<?php

namespace Tests\Feature;

use App\Jobs\ProcessLectureJob;
use App\Models\Book;
use App\Models\Course;
use App\Models\FlashcardDeck;
use App\Models\Folder;
use App\Models\FolderItem;
use App\Models\Lecture;
use App\Models\Summary;
use App\Models\User;
use App\Services\AudioDurationProbe;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Cross-user ownership of foreign keys accepted from the client.
 *
 * A student may only attach their OWN course / book / lecture / folder. A
 * foreign id must fail exactly like a non-existent one (no existence leak)
 * and must not create or change anything.
 */
class CrossUserOwnershipTest extends TestCase
{
    use RefreshDatabase;

    private const MISSING_ID = 999999;

    private User $alice;

    private User $bob;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Storage::fake('private');
        // No real ffprobe: report a short, allowed duration.
        $this->mock(AudioDurationProbe::class, fn ($mock) => $mock->shouldReceive('seconds')->andReturn(60));

        $this->alice = User::create(['name' => 'Alice', 'email' => 'alice@example.com', 'password' => 'password']);
        $this->bob = User::create(['name' => 'Bob', 'email' => 'bob@example.com', 'password' => 'password']);
    }

    // ---------------------------------------------------------------- helpers

    private function course(User $user, string $name = 'Anatomy'): Course
    {
        return Course::create(['user_id' => $user->id, 'name' => $name]);
    }

    private function book(User $user, ?Course $course = null): Book
    {
        return Book::create([
            'user_id' => $user->id,
            'course_id' => $course?->id,
            'title' => 'Reader',
            'file_path' => 'books/reader.pdf',
            'file_size' => 1024,
            'mime' => 'application/pdf',
        ]);
    }

    private function lecture(User $user, Course $course): Lecture
    {
        return Lecture::create([
            'user_id' => $user->id,
            'course_id' => $course->id,
            'title' => 'Lecture 1',
            'lecture_no' => 1,
            'audio_path' => 'audio/one.mp3',
            'audio_mime' => 'audio/mpeg',
            'audio_size' => 1024,
        ]);
    }

    private function summary(User $user): Summary
    {
        return Summary::create([
            'lecture_id' => $this->lecture($user, $this->course($user, 'Summary course'))->id,
            'title' => 'Lecture 1 Summary',
            'content_markdown' => '# Notes',
            'language' => 'en',
            'model' => 'gpt-test',
        ]);
    }

    /** PCM WAV, 8 kHz mono 16-bit. */
    private function wavBytes(int $payloadSize = 2000): string
    {
        $data = substr(str_repeat("\x00\x01", (int) ceil($payloadSize / 2)), 0, $payloadSize);

        return 'RIFF'.pack('V', 36 + strlen($data)).'WAVEfmt '.pack('V', 16).pack('v', 1).pack('v', 1)
            .pack('V', 8000).pack('V', 16000).pack('v', 2).pack('v', 16).'data'.pack('V', strlen($data)).$data;
    }

    private function postLecture(?User $as, array $fields): TestResponse
    {
        $payload = array_merge([
            'audio' => UploadedFile::fake()->createWithContent('lecture.wav', $this->wavBytes()),
            'lecture_no' => 1,
            'language' => 'en',
        ], $fields);

        $request = $as ? $this->actingAs($as) : $this;

        return $request->post('/api/v1/lectures', $payload, ['Accept' => 'application/json']);
    }

    /** Opens a one-part chunked upload for $user and returns its id. */
    private function stagedUpload(User $user): string
    {
        $audio = $this->wavBytes();

        $uploadId = $this->actingAs($user)->postJson('/api/v1/lectures/uploads', [
            'file_name' => 'lecture.wav',
            'size' => strlen($audio),
            'mime' => 'audio/wav',
        ])->assertCreated()->json('upload_id');

        $this->actingAs($user)->post("/api/v1/lectures/uploads/{$uploadId}/chunks", [
            'index' => 0,
            'chunk' => UploadedFile::fake()->createWithContent('part0', $audio),
        ])->assertOk();

        return $uploadId;
    }

    private function assertNoLectureStored(): void
    {
        $this->assertSame(0, Lecture::withTrashed()->count());
        $this->assertEmpty(Storage::disk('private')->allFiles('lectures'));
        Queue::assertNotPushed(ProcessLectureJob::class);
    }

    /** Foreign and missing ids must produce byte-identical 422 bodies. */
    private function assertSameRejection(TestResponse $foreign, TestResponse $missing, string $field): void
    {
        $foreign->assertStatus(422)->assertJsonValidationErrors([$field]);
        $missing->assertStatus(422)->assertJsonValidationErrors([$field]);
        $this->assertSame($missing->json(), $foreign->json());
    }

    // ------------------------------------------------- POST /lectures (simple)

    public function test_simple_lecture_upload_rejects_a_foreign_course(): void
    {
        $foreign = $this->postLecture($this->alice, ['course_id' => $this->course($this->bob)->id]);
        $missing = $this->postLecture($this->alice, ['course_id' => self::MISSING_ID]);

        $this->assertSameRejection($foreign, $missing, 'course_id');
        $this->assertNoLectureStored();
    }

    public function test_simple_lecture_upload_rejects_a_foreign_book(): void
    {
        $course = $this->course($this->alice);

        $foreign = $this->postLecture($this->alice, ['course_id' => $course->id, 'book_id' => $this->book($this->bob)->id]);
        $missing = $this->postLecture($this->alice, ['course_id' => $course->id, 'book_id' => self::MISSING_ID]);

        $this->assertSameRejection($foreign, $missing, 'book_id');
        $this->assertNoLectureStored();
    }

    public function test_simple_lecture_upload_accepts_own_course_and_book(): void
    {
        $course = $this->course($this->alice);
        $book = $this->book($this->alice, $course);

        $this->postLecture($this->alice, ['course_id' => $course->id, 'book_id' => $book->id])->assertCreated();

        $this->assertDatabaseHas('lectures', [
            'user_id' => $this->alice->id,
            'course_id' => $course->id,
            'book_id' => $book->id,
        ]);
    }

    public function test_simple_lecture_upload_still_works_with_course_name_and_no_ids(): void
    {
        $this->postLecture($this->alice, ['course_name' => 'New Course'])->assertCreated();

        $lecture = Lecture::firstOrFail();
        $this->assertNull($lecture->book_id);
        $this->assertSame($this->alice->id, $lecture->course->user_id);
    }

    public function test_simple_lecture_upload_requires_authentication(): void
    {
        $this->postLecture(null, ['course_id' => $this->course($this->bob)->id])->assertUnauthorized();
        $this->assertNoLectureStored();
    }

    // --------------------------------------- chunked upload /complete

    public function test_chunked_complete_rejects_a_foreign_course(): void
    {
        $foreignUpload = $this->stagedUpload($this->alice);
        $foreign = $this->actingAs($this->alice)->postJson("/api/v1/lectures/uploads/{$foreignUpload}/complete", [
            'course_id' => $this->course($this->bob)->id,
            'lecture_no' => 1,
        ]);
        $missing = $this->actingAs($this->alice)->postJson("/api/v1/lectures/uploads/{$foreignUpload}/complete", [
            'course_id' => self::MISSING_ID,
            'lecture_no' => 1,
        ]);

        $this->assertSameRejection($foreign, $missing, 'course_id');
        $this->assertNoLectureStored();
    }

    public function test_chunked_complete_rejects_a_foreign_book(): void
    {
        $course = $this->course($this->alice);
        $upload = $this->stagedUpload($this->alice);

        $foreign = $this->actingAs($this->alice)->postJson("/api/v1/lectures/uploads/{$upload}/complete", [
            'course_id' => $course->id,
            'book_id' => $this->book($this->bob)->id,
            'lecture_no' => 1,
        ]);
        $missing = $this->actingAs($this->alice)->postJson("/api/v1/lectures/uploads/{$upload}/complete", [
            'course_id' => $course->id,
            'book_id' => self::MISSING_ID,
            'lecture_no' => 1,
        ]);

        $this->assertSameRejection($foreign, $missing, 'book_id');
        $this->assertNoLectureStored();
    }

    public function test_chunked_complete_accepts_own_course_and_book(): void
    {
        $course = $this->course($this->alice);
        $book = $this->book($this->alice, $course);
        $upload = $this->stagedUpload($this->alice);

        $this->actingAs($this->alice)->postJson("/api/v1/lectures/uploads/{$upload}/complete", [
            'course_id' => $course->id,
            'book_id' => $book->id,
            'lecture_no' => 2,
        ])->assertCreated();

        $this->assertDatabaseHas('lectures', [
            'user_id' => $this->alice->id,
            'course_id' => $course->id,
            'book_id' => $book->id,
            'lecture_no' => 2,
        ]);
    }

    public function test_chunked_complete_requires_authentication(): void
    {
        $upload = $this->stagedUpload($this->alice);
        $this->app['auth']->forgetGuards();

        $this->postJson("/api/v1/lectures/uploads/{$upload}/complete", [
            'course_id' => $this->course($this->bob)->id,
            'lecture_no' => 1,
        ])->assertUnauthorized();

        $this->assertNoLectureStored();
    }

    // ------------------------------------------------ decks (store/update)

    public function test_deck_store_rejects_a_foreign_course_or_lecture(): void
    {
        $bobCourse = $this->course($this->bob);
        $bobLecture = $this->lecture($this->bob, $bobCourse);

        $this->assertSameRejection(
            $this->actingAs($this->alice)->postJson('/api/v1/decks', ['name' => 'X', 'course_id' => $bobCourse->id]),
            $this->actingAs($this->alice)->postJson('/api/v1/decks', ['name' => 'X', 'course_id' => self::MISSING_ID]),
            'course_id',
        );

        $this->assertSameRejection(
            $this->actingAs($this->alice)->postJson('/api/v1/decks', ['name' => 'X', 'lecture_id' => $bobLecture->id]),
            $this->actingAs($this->alice)->postJson('/api/v1/decks', ['name' => 'X', 'lecture_id' => self::MISSING_ID]),
            'lecture_id',
        );

        $this->assertSame(0, FlashcardDeck::count());
    }

    public function test_deck_store_rejects_an_archived_own_lecture(): void
    {
        $lecture = $this->lecture($this->alice, $this->course($this->alice));
        $lecture->delete(); // archives (soft delete)

        $this->actingAs($this->alice)->postJson('/api/v1/decks', ['name' => 'X', 'lecture_id' => $lecture->id])
            ->assertStatus(422)->assertJsonValidationErrors(['lecture_id']);

        $this->assertSame(0, FlashcardDeck::count());
    }

    public function test_deck_store_accepts_own_course_and_lecture_and_none(): void
    {
        $course = $this->course($this->alice);
        $lecture = $this->lecture($this->alice, $course);

        $this->actingAs($this->alice)->postJson('/api/v1/decks', [
            'name' => 'Linked', 'course_id' => $course->id, 'lecture_id' => $lecture->id,
        ])->assertCreated();

        $this->actingAs($this->alice)->postJson('/api/v1/decks', ['name' => 'Loose'])->assertCreated();

        $this->assertDatabaseHas('flashcard_decks', [
            'user_id' => $this->alice->id, 'name' => 'Linked', 'course_id' => $course->id, 'lecture_id' => $lecture->id,
        ]);
        $this->assertDatabaseHas('flashcard_decks', [
            'user_id' => $this->alice->id, 'name' => 'Loose', 'course_id' => null, 'lecture_id' => null,
        ]);
    }

    public function test_deck_update_rejects_foreign_ids_and_leaves_the_deck_unchanged(): void
    {
        $course = $this->course($this->alice);
        $lecture = $this->lecture($this->alice, $course);
        $deck = $this->alice->flashcardDecks()->create([
            'name' => 'Mine', 'course_id' => $course->id, 'lecture_id' => $lecture->id,
        ]);

        $bobCourse = $this->course($this->bob);
        $bobLecture = $this->lecture($this->bob, $bobCourse);

        $this->assertSameRejection(
            $this->actingAs($this->alice)->putJson("/api/v1/decks/{$deck->id}", ['course_id' => $bobCourse->id]),
            $this->actingAs($this->alice)->putJson("/api/v1/decks/{$deck->id}", ['course_id' => self::MISSING_ID]),
            'course_id',
        );
        $this->assertSameRejection(
            $this->actingAs($this->alice)->putJson("/api/v1/decks/{$deck->id}", ['lecture_id' => $bobLecture->id]),
            $this->actingAs($this->alice)->putJson("/api/v1/decks/{$deck->id}", ['lecture_id' => self::MISSING_ID]),
            'lecture_id',
        );

        $deck->refresh();
        $this->assertSame('Mine', $deck->name);
        $this->assertSame($course->id, $deck->course_id);
        $this->assertSame($lecture->id, $deck->lecture_id);
    }

    public function test_deck_update_without_the_fields_keeps_existing_relations(): void
    {
        $course = $this->course($this->alice);
        $lecture = $this->lecture($this->alice, $course);
        $deck = $this->alice->flashcardDecks()->create([
            'name' => 'Mine', 'course_id' => $course->id, 'lecture_id' => $lecture->id,
        ]);

        $this->actingAs($this->alice)->putJson("/api/v1/decks/{$deck->id}", ['name' => 'Renamed'])->assertOk();

        $deck->refresh();
        $this->assertSame('Renamed', $deck->name);
        $this->assertSame($course->id, $deck->course_id);
        $this->assertSame($lecture->id, $deck->lecture_id);

        $other = $this->course($this->alice, 'Other');
        $this->actingAs($this->alice)->putJson("/api/v1/decks/{$deck->id}", ['course_id' => $other->id])->assertOk();
        $this->assertSame($other->id, $deck->refresh()->course_id);
    }

    public function test_deck_endpoints_require_authentication(): void
    {
        $this->postJson('/api/v1/decks', ['name' => 'X'])->assertUnauthorized();
        $this->putJson('/api/v1/decks/1', ['name' => 'X'])->assertUnauthorized();
    }

    // ------------------------------------------------ POST /summaries/{id}/move

    public function test_move_rejects_a_foreign_folder_and_changes_nothing(): void
    {
        $summary = $this->summary($this->alice);
        $bobFolder = Folder::create(['user_id' => $this->bob->id, 'name' => 'Bob folder']);

        $this->assertSameRejection(
            $this->actingAs($this->alice)->postJson("/api/v1/summaries/{$summary->id}/move", ['folder_id' => $bobFolder->id]),
            $this->actingAs($this->alice)->postJson("/api/v1/summaries/{$summary->id}/move", ['folder_id' => self::MISSING_ID]),
            'folder_id',
        );

        $this->assertSame(0, FolderItem::count());
    }

    public function test_move_rejects_a_foreign_course(): void
    {
        $summary = $this->summary($this->alice);
        $folder = Folder::create(['user_id' => $this->alice->id, 'name' => 'Mine']);

        $this->assertSameRejection(
            $this->actingAs($this->alice)->postJson("/api/v1/summaries/{$summary->id}/move", [
                'folder_id' => $folder->id, 'course_id' => $this->course($this->bob)->id,
            ]),
            $this->actingAs($this->alice)->postJson("/api/v1/summaries/{$summary->id}/move", [
                'folder_id' => $folder->id, 'course_id' => self::MISSING_ID,
            ]),
            'course_id',
        );

        $this->assertSame(0, FolderItem::count());
    }

    public function test_move_into_own_folder_succeeds_and_a_foreign_move_keeps_it_there(): void
    {
        $summary = $this->summary($this->alice);
        $folder = Folder::create(['user_id' => $this->alice->id, 'name' => 'Mine']);

        $this->actingAs($this->alice)->postJson("/api/v1/summaries/{$summary->id}/move", ['folder_id' => $folder->id])
            ->assertOk();

        $this->assertDatabaseHas('folder_items', ['summary_id' => $summary->id, 'folder_id' => $folder->id]);

        $bobFolder = Folder::create(['user_id' => $this->bob->id, 'name' => 'Bob folder']);
        $this->actingAs($this->alice)->postJson("/api/v1/summaries/{$summary->id}/move", ['folder_id' => $bobFolder->id])
            ->assertStatus(422);

        $this->assertDatabaseHas('folder_items', ['summary_id' => $summary->id, 'folder_id' => $folder->id]);
        $this->assertDatabaseMissing('folder_items', ['folder_id' => $bobFolder->id]);
    }

    public function test_move_requires_authentication(): void
    {
        $summary = $this->summary($this->alice);

        $this->postJson("/api/v1/summaries/{$summary->id}/move", ['folder_id' => 1])->assertUnauthorized();
    }
}
