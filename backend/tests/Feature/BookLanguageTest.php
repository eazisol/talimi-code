<?php

namespace Tests\Feature;

use App\Models\Book;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * A book's language follows the lecture contract: one `language` string that
 * holds a known code (en, he, ar, fr, es) or a language name typed through
 * the "Other" option. Unlike lectures it is nullable (no "auto").
 */
class BookLanguageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('private');
    }

    private function makeUser(string $email = 'alice@example.com'): User
    {
        return User::create([
            'name' => 'Test User',
            'email' => $email,
            'password' => 'password',
        ]);
    }

    private function makeBook(User $user, ?string $language = null): Book
    {
        return Book::create([
            'user_id' => $user->id,
            'title' => 'Existing Book',
            'language' => $language,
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

    public static function knownLanguages(): array
    {
        return [
            'en' => ['en', 'en'],
            'he' => ['he', 'he'],
            'ar' => ['ar', 'ar'],
            'fr' => ['fr', 'fr'],
            'es' => ['es', 'es'],
            'uppercase code is normalised' => ['EN', 'en'],
        ];
    }

    #[DataProvider('knownLanguages')]
    public function test_book_can_be_created_with_each_known_language(string $sent, string $stored): void
    {
        $user = $this->makeUser();

        $this->actingAs($user)
            ->postJson('/api/v1/books', $this->payload(['language' => $sent]))
            ->assertCreated()
            ->assertJsonPath('book.language', $stored);

        $this->assertDatabaseHas('books', ['user_id' => $user->id, 'language' => $stored]);
    }

    public function test_other_language_free_text_is_persisted_and_returned(): void
    {
        $user = $this->makeUser();

        $id = $this->actingAs($user)
            ->post('/api/v1/books', $this->payload(['language' => '  Swiss   German ']), ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('book.language', 'Swiss German')
            ->json('book.id');

        $this->assertSame('Swiss German', Book::find($id)->language);

        $this->actingAs($user)->getJson("/api/v1/books/{$id}")
            ->assertOk()
            ->assertJsonPath('book.language', 'Swiss German');
    }

    public function test_non_latin_language_name_is_accepted(): void
    {
        $user = $this->makeUser();

        $this->actingAs($user)
            ->postJson('/api/v1/books', $this->payload(['language' => 'Türkçe']))
            ->assertCreated()
            ->assertJsonPath('book.language', 'Türkçe');
    }

    public function test_other_without_free_text_is_rejected(): void
    {
        $user = $this->makeUser();

        foreach (['other', 'Other', ' OTHER '] as $value) {
            $this->actingAs($user)
                ->postJson('/api/v1/books', $this->payload(['language' => $value]))
                ->assertStatus(422)
                ->assertJsonValidationErrors('language');
        }

        $this->assertDatabaseCount('books', 0);
    }

    public function test_free_text_longer_than_64_characters_is_rejected(): void
    {
        $user = $this->makeUser();

        $this->actingAs($user)
            ->postJson('/api/v1/books', $this->payload(['language' => str_repeat('a', 65)]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('language');

        $this->actingAs($user)
            ->postJson('/api/v1/books', $this->payload(['language' => str_repeat('a', 64)]))
            ->assertCreated();
    }

    public function test_invalid_language_is_rejected(): void
    {
        $user = $this->makeUser();

        foreach (['<script>', 'English123', 'en; DROP TABLE', ['en']] as $value) {
            $this->actingAs($user)
                ->postJson('/api/v1/books', $this->payload(['language' => $value]))
                ->assertStatus(422)
                ->assertJsonValidationErrors('language');
        }

        $this->assertDatabaseCount('books', 0);
    }

    public function test_language_is_optional(): void
    {
        $user = $this->makeUser();

        $this->actingAs($user)
            ->postJson('/api/v1/books', $this->payload())
            ->assertCreated()
            ->assertJsonPath('book.language', null);

        $this->actingAs($user)
            ->post('/api/v1/books', $this->payload(['language' => '']), ['Accept' => 'application/json'])
            ->assertCreated()
            ->assertJsonPath('book.language', null);

        $this->actingAs($user)
            ->postJson('/api/v1/books', $this->payload(['language' => 'auto']))
            ->assertCreated()
            ->assertJsonPath('book.language', null);

        $this->assertSame(3, Book::whereNull('language')->count());
    }

    public function test_owner_can_update_language(): void
    {
        $user = $this->makeUser();
        $book = $this->makeBook($user, 'en');

        $this->actingAs($user)
            ->patchJson("/api/v1/books/{$book->id}", ['language' => 'Turkish'])
            ->assertOk()
            ->assertJsonPath('book.language', 'Turkish')
            ->assertJsonPath('book.title', 'Existing Book');

        $this->assertSame('Turkish', $book->fresh()->language);

        $this->actingAs($user)
            ->patchJson("/api/v1/books/{$book->id}", ['language' => 'he', 'title' => 'Renamed', 'author' => 'A. Writer'])
            ->assertOk()
            ->assertJsonPath('book.language', 'he')
            ->assertJsonPath('book.title', 'Renamed')
            ->assertJsonPath('book.author', 'A. Writer');

        // Clearing the language is allowed.
        $this->actingAs($user)
            ->patchJson("/api/v1/books/{$book->id}", ['language' => null])
            ->assertOk()
            ->assertJsonPath('book.language', null);

        $this->assertNull($book->fresh()->language);
    }

    public function test_patch_without_language_keeps_it(): void
    {
        $user = $this->makeUser();
        $book = $this->makeBook($user, 'ar');

        $this->actingAs($user)
            ->patchJson("/api/v1/books/{$book->id}", ['title' => 'New title'])
            ->assertOk()
            ->assertJsonPath('book.language', 'ar');

        $this->assertSame('ar', $book->fresh()->language);
    }

    public function test_patch_validates_language_like_create(): void
    {
        $user = $this->makeUser();
        $book = $this->makeBook($user, 'en');

        foreach (['other', str_repeat('a', 65), '123'] as $value) {
            $this->actingAs($user)
                ->patchJson("/api/v1/books/{$book->id}", ['language' => $value])
                ->assertStatus(422)
                ->assertJsonValidationErrors('language');
        }

        $this->actingAs($user)
            ->patchJson("/api/v1/books/{$book->id}", ['title' => ''])
            ->assertStatus(422)
            ->assertJsonValidationErrors('title');

        $this->assertSame('en', $book->fresh()->language);
    }

    public function test_patch_cannot_replace_file_or_owner(): void
    {
        $user = $this->makeUser();
        $other = $this->makeUser('bob@example.com');
        $book = $this->makeBook($user);

        $this->actingAs($user)
            ->patchJson("/api/v1/books/{$book->id}", [
                'language' => 'fr',
                'user_id' => $other->id,
                'file_path' => 'books/evil.pdf',
                'mime' => 'text/html',
            ])
            ->assertOk();

        $fresh = $book->fresh();
        $this->assertSame('fr', $fresh->language);
        $this->assertSame($user->id, $fresh->user_id);
        $this->assertSame('books/existing.pdf', $fresh->file_path);
        $this->assertSame('application/pdf', $fresh->mime);
    }

    public function test_user_cannot_update_another_users_book_language(): void
    {
        $alice = $this->makeUser();
        $bob = $this->makeUser('bob@example.com');
        $bobBook = $this->makeBook($bob, 'en');

        $this->actingAs($alice)
            ->patchJson("/api/v1/books/{$bobBook->id}", ['language' => 'he'])
            ->assertNotFound();

        $this->assertSame('en', $bobBook->fresh()->language);
    }

    public function test_unauthenticated_requests_are_rejected(): void
    {
        $owner = $this->makeUser();
        $book = $this->makeBook($owner, 'en');

        $this->postJson('/api/v1/books', $this->payload(['language' => 'en']))->assertUnauthorized();
        $this->patchJson("/api/v1/books/{$book->id}", ['language' => 'he'])->assertUnauthorized();
        $this->getJson('/api/v1/books')->assertUnauthorized();

        $this->assertSame('en', $book->fresh()->language);
    }

    public function test_language_is_part_of_index_show_and_store_responses(): void
    {
        $user = $this->makeUser();
        $this->makeBook($user, 'Turkish');
        $untagged = $this->makeBook($user);

        $this->actingAs($user)->getJson('/api/v1/books')
            ->assertOk()
            ->assertJsonStructure(['data' => [['id', 'title', 'author', 'language', 'course_id']]])
            ->assertJsonFragment(['language' => 'Turkish']);

        $this->actingAs($user)->getJson("/api/v1/books/{$untagged->id}")
            ->assertOk()
            ->assertJsonStructure(['book' => ['id', 'title', 'language']])
            ->assertJsonPath('book.language', null);

        $this->actingAs($user)->postJson('/api/v1/books', $this->payload(['language' => 'es']))
            ->assertCreated()
            ->assertJsonStructure(['message', 'book' => ['id', 'title', 'language']]);
    }
}
