<?php

namespace Tests\Feature;

use App\Models\Book;
use App\Models\Course;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * AUD-P1-004: a book may only be attached to a course owned by the uploader.
 *
 * The rule applies on create (POST /books) and on edit (PATCH /books/{id}),
 * which may move a book between the user's own courses only.
 */
class BookCourseOwnershipTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('private');
    }

    private function makeUser(string $email): User
    {
        return User::create([
            'name' => 'Test User',
            'email' => $email,
            'password' => 'password',
        ]);
    }

    private function makeCourse(User $user, string $name = 'Anatomy'): Course
    {
        return Course::create(['user_id' => $user->id, 'name' => $name]);
    }

    private function makeBook(User $user, ?Course $course = null): Book
    {
        return Book::create([
            'user_id' => $user->id,
            'course_id' => $course?->id,
            'title' => 'Existing Book',
            'file_path' => 'books/existing.pdf',
            'file_size' => 1024,
            'mime' => 'application/pdf',
        ]);
    }

    private function payload(array $overrides = []): array
    {
        return array_merge([
            'title' => 'Course Reader',
            'file' => UploadedFile::fake()->create('reader.pdf', 12, 'application/pdf'),
        ], $overrides);
    }

    public function test_user_cannot_create_book_in_another_users_course(): void
    {
        $alice = $this->makeUser('alice@example.com');
        $bob = $this->makeUser('bob@example.com');
        $bobCourse = $this->makeCourse($bob);

        $this->actingAs($alice)
            ->postJson('/api/v1/books', $this->payload(['course_id' => $bobCourse->id]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('course_id');

        $this->assertDatabaseCount('books', 0);
        $this->assertSame(0, $bobCourse->books()->count());
        $this->assertEmpty(Storage::disk('private')->allFiles());
    }

    public function test_foreign_and_nonexistent_course_return_identical_error(): void
    {
        $alice = $this->makeUser('alice@example.com');
        $bob = $this->makeUser('bob@example.com');
        $bobCourse = $this->makeCourse($bob);

        $foreign = $this->actingAs($alice)
            ->postJson('/api/v1/books', $this->payload(['course_id' => $bobCourse->id]))
            ->assertStatus(422)
            ->json('errors.course_id');

        $missing = $this->actingAs($alice)
            ->postJson('/api/v1/books', $this->payload(['course_id' => 999999]))
            ->assertStatus(422)
            ->json('errors.course_id');

        $this->assertSame($missing, $foreign);
        $this->assertDatabaseCount('books', 0);
    }

    public function test_user_can_create_book_in_own_course(): void
    {
        $alice = $this->makeUser('alice@example.com');
        $course = $this->makeCourse($alice);

        $this->actingAs($alice)
            ->postJson('/api/v1/books', $this->payload(['course_id' => $course->id]))
            ->assertCreated()
            ->assertJsonPath('book.course.id', $course->id);

        $this->assertDatabaseHas('books', [
            'user_id' => $alice->id,
            'course_id' => $course->id,
        ]);
    }

    public function test_user_can_create_book_without_course(): void
    {
        $alice = $this->makeUser('alice@example.com');

        $this->actingAs($alice)
            ->postJson('/api/v1/books', $this->payload(['course_id' => null]))
            ->assertCreated();

        $this->actingAs($alice)
            ->postJson('/api/v1/books', $this->payload())
            ->assertCreated();

        $this->assertSame(2, Book::where('user_id', $alice->id)->whereNull('course_id')->count());
    }

    public function test_multipart_form_upload_with_own_course_still_works(): void
    {
        // Frontend sends multipart/form-data, so course_id arrives as a string.
        $alice = $this->makeUser('alice@example.com');
        $course = $this->makeCourse($alice);

        $this->actingAs($alice)
            ->post('/api/v1/books', $this->payload(['course_id' => (string) $course->id]), ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('book.course.id', $course->id);
    }

    public function test_user_cannot_move_book_into_another_users_course(): void
    {
        $alice = $this->makeUser('alice@example.com');
        $bob = $this->makeUser('bob@example.com');
        $aliceCourse = $this->makeCourse($alice);
        $bobCourse = $this->makeCourse($bob);
        $book = $this->makeBook($alice, $aliceCourse);

        $foreign = $this->actingAs($alice)
            ->patchJson("/api/v1/books/{$book->id}", ['course_id' => $bobCourse->id])
            ->assertStatus(422)
            ->assertJsonValidationErrors('course_id')
            ->json('errors.course_id');

        $missing = $this->actingAs($alice)
            ->patchJson("/api/v1/books/{$book->id}", ['course_id' => 999999])
            ->assertStatus(422)
            ->json('errors.course_id');

        $this->assertSame($missing, $foreign);
        $this->assertSame($aliceCourse->id, $book->fresh()->course_id);
        $this->assertSame(0, $bobCourse->books()->count());
    }

    public function test_user_can_move_book_into_own_course(): void
    {
        $alice = $this->makeUser('alice@example.com');
        $first = $this->makeCourse($alice, 'Anatomy');
        $second = $this->makeCourse($alice, 'Physiology');
        $book = $this->makeBook($alice, $first);

        $this->actingAs($alice)
            ->patchJson("/api/v1/books/{$book->id}", ['course_id' => $second->id])
            ->assertOk()
            ->assertJsonPath('book.course.id', $second->id);

        $this->assertSame($second->id, $book->fresh()->course_id);
    }

    public function test_user_cannot_edit_another_users_book(): void
    {
        $alice = $this->makeUser('alice@example.com');
        $bob = $this->makeUser('bob@example.com');
        $aliceCourse = $this->makeCourse($alice);
        $bobCourse = $this->makeCourse($bob);
        $bobBook = $this->makeBook($bob, $bobCourse);

        $this->actingAs($alice)
            ->patchJson("/api/v1/books/{$bobBook->id}", ['course_id' => $aliceCourse->id, 'title' => 'Hijacked'])
            ->assertNotFound();

        $fresh = $bobBook->fresh();
        $this->assertSame($bobCourse->id, $fresh->course_id);
        $this->assertSame('Existing Book', $fresh->title);
    }

    public function test_put_is_not_an_update_route(): void
    {
        $alice = $this->makeUser('alice@example.com');
        $book = $this->makeBook($alice);

        $this->actingAs($alice)
            ->putJson("/api/v1/books/{$book->id}", ['title' => 'Changed'])
            ->assertStatus(405);

        $this->assertSame('Existing Book', $book->fresh()->title);
    }

    public function test_user_cannot_access_or_delete_another_users_book(): void
    {
        $alice = $this->makeUser('alice@example.com');
        $bob = $this->makeUser('bob@example.com');
        $bobCourse = $this->makeCourse($bob);
        $bobBook = $this->makeBook($bob, $bobCourse);

        $this->actingAs($alice)->getJson("/api/v1/books/{$bobBook->id}")->assertNotFound();
        $this->actingAs($alice)->deleteJson("/api/v1/books/{$bobBook->id}")->assertNotFound();

        $this->assertDatabaseHas('books', [
            'id' => $bobBook->id,
            'user_id' => $bob->id,
            'course_id' => $bobCourse->id,
        ]);
    }
}
