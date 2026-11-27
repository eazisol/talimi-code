<?php

namespace Tests\Feature;

use App\Models\Book;
use App\Models\Course;
use App\Models\FlashcardDeck;
use App\Models\Lecture;
use App\Models\Plan;
use App\Models\Summary;
use App\Models\SummaryShare;
use App\Models\UsageCounter;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class Phase1ApiGapsTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(string $email = 'owner@example.com'): User
    {
        return User::create([
            'name' => 'Test User',
            'email' => $email,
            'password' => 'password',
        ]);
    }

    private function makeCourse(User $user): Course
    {
        return Course::create([
            'user_id' => $user->id,
            'name' => 'Anatomy',
        ]);
    }

    private function makeBook(User $user): Book
    {
        return Book::create([
            'user_id' => $user->id,
            'course_id' => $this->makeCourse($user)->id,
            'title' => 'Course Reader',
            'author' => 'Dr. Notes',
            'pages' => 120,
            'file_path' => 'books/reader.pdf',
            'file_size' => 2048,
            'mime' => 'application/pdf',
        ]);
    }

    private function makeLecture(User $user, ?Book $book = null): Lecture
    {
        return Lecture::create([
            'user_id' => $user->id,
            'course_id' => $book?->course_id ?? $this->makeCourse($user)->id,
            'book_id' => $book?->id,
            'title' => 'Lecture 1',
            'lecture_no' => 1,
            'language' => 'en',
            'audio_path' => 'audio/one.mp3',
            'audio_mime' => 'audio/mpeg',
            'audio_size' => 1024,
        ]);
    }

    private function makeSummary(User $user, ?Book $book = null, array $attributes = []): Summary
    {
        return Summary::create(array_merge([
            'lecture_id' => $this->makeLecture($user, $book)->id,
            'title' => 'Cell Biology',
            'content_markdown' => '# Notes',
            'content_html' => '<p>Notes</p>',
            'language' => 'en',
            'model' => 'gpt-test',
        ], $attributes));
    }

    private function makeDeck(User $user): FlashcardDeck
    {
        return FlashcardDeck::create([
            'user_id' => $user->id,
            'name' => 'Exam deck',
        ]);
    }

    public function test_it_creates_a_flashcard_in_an_owned_deck(): void
    {
        $user = $this->makeUser();
        $deck = $this->makeDeck($user);

        $this->actingAs($user)
            ->postJson("/api/v1/decks/{$deck->id}/cards", [
                'front' => 'What produces ATP?',
                'back' => 'Mitochondria',
            ])
            ->assertCreated()
            ->assertJsonPath('data.front', 'What produces ATP?')
            ->assertJsonPath('data.back', 'Mitochondria');

        $this->assertDatabaseHas('flashcards', [
            'deck_id' => $deck->id,
            'front' => 'What produces ATP?',
            'back' => 'Mitochondria',
        ]);
    }

    public function test_create_flashcard_validates_required_content(): void
    {
        $user = $this->makeUser();
        $deck = $this->makeDeck($user);

        $this->actingAs($user)
            ->postJson("/api/v1/decks/{$deck->id}/cards", [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['front', 'back']);

        $this->assertDatabaseCount('flashcards', 0);
    }

    public function test_create_flashcard_returns_404_for_another_users_deck(): void
    {
        $owner = $this->makeUser('owner@example.com');
        $intruder = $this->makeUser('intruder@example.com');
        $deck = $this->makeDeck($owner);

        $this->actingAs($intruder)
            ->postJson("/api/v1/decks/{$deck->id}/cards", [
                'front' => 'Mine?',
                'back' => 'No',
            ])
            ->assertNotFound();

        $this->assertDatabaseCount('flashcards', 0);
    }

    public function test_it_updates_an_owned_flashcard(): void
    {
        $user = $this->makeUser();
        $card = $this->makeDeck($user)->flashcards()->create([
            'front' => 'Old front',
            'back' => 'Old back',
        ]);

        $this->actingAs($user)
            ->putJson("/api/v1/cards/{$card->id}", [
                'front' => 'New front',
                'back' => 'New back',
            ])
            ->assertOk()
            ->assertJsonPath('data.front', 'New front')
            ->assertJsonPath('data.back', 'New back');

        $this->assertDatabaseHas('flashcards', [
            'id' => $card->id,
            'front' => 'New front',
            'back' => 'New back',
        ]);
    }

    public function test_update_flashcard_accepts_a_partial_update_and_preserves_the_other_side(): void
    {
        $user = $this->makeUser();
        $card = $this->makeDeck($user)->flashcards()->create([
            'front' => 'Old front',
            'back' => 'Old back',
        ]);

        $this->actingAs($user)
            ->putJson("/api/v1/cards/{$card->id}", ['front' => 'Only front'])
            ->assertOk()
            ->assertJsonPath('data.front', 'Only front')
            ->assertJsonPath('data.back', 'Old back');

        $this->actingAs($user)
            ->putJson("/api/v1/cards/{$card->id}", ['back' => 'Only back'])
            ->assertOk()
            ->assertJsonPath('data.front', 'Only front')
            ->assertJsonPath('data.back', 'Only back');

        $this->assertDatabaseHas('flashcards', [
            'id' => $card->id,
            'front' => 'Only front',
            'back' => 'Only back',
        ]);
    }

    public function test_update_flashcard_validates_required_content(): void
    {
        $user = $this->makeUser();
        $card = $this->makeDeck($user)->flashcards()->create([
            'front' => 'Old front',
            'back' => 'Old back',
        ]);

        $invalid = [
            'empty body' => [[], ['front', 'back']],
            'blank front' => [['front' => ''], ['front']],
            'whitespace back' => [['back' => '   '], ['back']],
            'null front' => [['front' => null, 'back' => 'New back'], ['front']],
            'blank both' => [['front' => '', 'back' => ''], ['front', 'back']],
            'non-string back' => [['back' => ['x']], ['back']],
            'too long front' => [['front' => str_repeat('a', 2001)], ['front']],
        ];

        foreach ($invalid as $label => [$payload, $errors]) {
            $this->actingAs($user)
                ->putJson("/api/v1/cards/{$card->id}", $payload)
                ->assertUnprocessable()
                ->assertJsonValidationErrors($errors);
        }

        $this->assertDatabaseHas('flashcards', [
            'id' => $card->id,
            'front' => 'Old front',
            'back' => 'Old back',
        ]);
    }

    public function test_create_flashcard_requires_both_sides(): void
    {
        $user = $this->makeUser();
        $deck = $this->makeDeck($user);

        $this->actingAs($user)
            ->postJson("/api/v1/decks/{$deck->id}/cards", ['front' => 'Only front'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['back']);

        $this->actingAs($user)
            ->postJson("/api/v1/decks/{$deck->id}/cards", ['back' => 'Only back'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['front']);

        $this->actingAs($user)
            ->postJson("/api/v1/decks/{$deck->id}/cards", ['front' => '', 'back' => ''])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['front', 'back']);

        $this->assertDatabaseCount('flashcards', 0);
    }

    public function test_update_flashcard_returns_404_for_another_users_card(): void
    {
        $owner = $this->makeUser('owner@example.com');
        $intruder = $this->makeUser('intruder@example.com');
        $card = $this->makeDeck($owner)->flashcards()->create([
            'front' => 'Owner front',
            'back' => 'Owner back',
        ]);

        $this->actingAs($intruder)
            ->putJson("/api/v1/cards/{$card->id}", [
                'front' => 'Stolen front',
                'back' => 'Stolen back',
            ])
            ->assertNotFound();

        $this->assertDatabaseHas('flashcards', [
            'id' => $card->id,
            'front' => 'Owner front',
            'back' => 'Owner back',
        ]);
    }

    public function test_it_deletes_an_owned_flashcard(): void
    {
        $user = $this->makeUser();
        $card = $this->makeDeck($user)->flashcards()->create([
            'front' => 'Front',
            'back' => 'Back',
        ]);

        $this->actingAs($user)
            ->deleteJson("/api/v1/cards/{$card->id}")
            ->assertNoContent();

        $this->assertDatabaseMissing('flashcards', ['id' => $card->id]);
    }

    public function test_delete_flashcard_returns_404_for_another_users_card(): void
    {
        $owner = $this->makeUser('owner@example.com');
        $intruder = $this->makeUser('intruder@example.com');
        $card = $this->makeDeck($owner)->flashcards()->create([
            'front' => 'Owner front',
            'back' => 'Owner back',
        ]);

        $this->actingAs($intruder)
            ->deleteJson("/api/v1/cards/{$card->id}")
            ->assertNotFound();

        $this->assertDatabaseHas('flashcards', ['id' => $card->id]);
    }

    public function test_it_lists_summaries_for_an_owned_book(): void
    {
        $user = $this->makeUser();
        $book = $this->makeBook($user);
        $summary = $this->makeSummary($user, $book);
        $this->makeSummary($user);

        $this->actingAs($user)
            ->getJson("/api/v1/books/{$book->id}/summaries")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $summary->id)
            ->assertJsonPath('data.0.content_markdown', '# Notes');
    }

    public function test_book_summaries_return_404_for_another_users_book(): void
    {
        $owner = $this->makeUser('owner@example.com');
        $intruder = $this->makeUser('intruder@example.com');
        $book = $this->makeBook($owner);
        $this->makeSummary($owner, $book);

        $this->actingAs($intruder)
            ->getJson("/api/v1/books/{$book->id}/summaries")
            ->assertNotFound();
    }

    public function test_it_uploads_a_book_and_returns_course_metadata(): void
    {
        Storage::fake('private');

        $user = $this->makeUser();
        $course = $this->makeCourse($user);

        $this->actingAs($user)
            ->post('/api/v1/books', [
                'title' => 'Course Reader',
                'course_id' => $course->id,
                'file' => UploadedFile::fake()->create('reader.pdf', 12, 'application/pdf'),
            ])
            ->assertCreated()
            ->assertJsonPath('book.title', 'Course Reader')
            ->assertJsonPath('book.course.id', $course->id)
            ->assertJsonPath('book.course.name', 'Anatomy')
            ->assertJsonPath('book.summaries_count', 0);

        $book = Book::firstOrFail();

        $this->assertDatabaseHas('books', [
            'id' => $book->id,
            'user_id' => $user->id,
            'course_id' => $course->id,
            'title' => 'Course Reader',
        ]);
        Storage::disk('private')->assertExists($book->file_path);
    }

    public function test_it_accepts_epub_book_uploads(): void
    {
        Storage::fake('private');

        $user = $this->makeUser();

        $this->actingAs($user)
            ->post('/api/v1/books', [
                'title' => 'EPUB Reader',
                'file' => UploadedFile::fake()->create('reader.epub', 12, 'application/epub+zip'),
            ])
            ->assertCreated()
            ->assertJsonPath('book.title', 'EPUB Reader');

        $this->assertDatabaseHas('books', [
            'user_id' => $user->id,
            'title' => 'EPUB Reader',
        ]);
    }

    public function test_share_persists_a_token_and_public_summary_uses_it_without_pii(): void
    {
        $user = $this->makeUser();
        $summary = $this->makeSummary($user);

        $shareResponse = $this->actingAs($user)
            ->postJson("/api/v1/summaries/{$summary->id}/share")
            ->assertOk()
            ->assertJsonStructure(['share_token', 'share_url']);

        $token = $shareResponse->json('share_token');

        $this->assertDatabaseHas('summary_shares', [
            'summary_id' => $summary->id,
            'token' => $token,
        ]);

        $response = $this->getJson("/api/v1/public/summaries/{$summary->id}?token={$token}")
            ->assertOk()
            ->assertJsonPath('title', 'Cell Biology')
            ->assertJsonPath('content_html', '<p>Notes</p>')
            ->assertJsonPath('content_markdown', '# Notes')
            ->assertJsonMissingPath('user')
            ->assertJsonMissingPath('email')
            ->assertJsonMissingPath('lecture_id');

        $this->assertEqualsCanonicalizing(
            ['title', 'content_html', 'content_markdown', 'language', 'created_at'],
            array_keys($response->json())
        );
    }

    public function test_public_summary_returns_404_for_missing_wrong_or_expired_tokens(): void
    {
        $user = $this->makeUser();
        $summary = $this->makeSummary($user);
        $otherSummary = $this->makeSummary($user, null, ['title' => 'Other']);
        $share = SummaryShare::create([
            'summary_id' => $summary->id,
            'token' => str_repeat('a', 64),
        ]);
        SummaryShare::create([
            'summary_id' => $summary->id,
            'token' => str_repeat('b', 64),
            'expires_at' => now()->subMinute(),
        ]);

        $this->getJson("/api/v1/public/summaries/{$summary->id}")
            ->assertNotFound();

        $this->getJson("/api/v1/public/summaries/{$summary->id}?token=wrong")
            ->assertNotFound();

        $this->getJson("/api/v1/public/summaries/{$otherSummary->id}?token={$share->token}")
            ->assertNotFound();

        $this->getJson("/api/v1/public/summaries/{$summary->id}?token=".str_repeat('b', 64))
            ->assertNotFound();
    }

    public function test_profile_update_accepts_notification_preferences(): void
    {
        $user = $this->makeUser();

        $this->actingAs($user)
            ->putJson('/api/v1/profile', [
                'notification_preferences' => [
                    'email_summaries' => false,
                    'email_sessions' => true,
                    'product_updates' => true,
                ],
            ])
            ->assertOk()
            ->assertJsonPath('user.notification_preferences.email_summaries', false)
            ->assertJsonPath('user.notification_preferences.email_sessions', true)
            ->assertJsonPath('user.notification_preferences.product_updates', true);

        // assertEquals: a MySQL JSON column returns the keys in its own order, which is not part of the contract
        $this->assertEquals([
            'email_summaries' => false,
            'email_sessions' => true,
            'product_updates' => true,
        ], $user->fresh()->notification_preferences);
    }

    public function test_profile_update_validates_notification_preferences(): void
    {
        $user = $this->makeUser();

        $this->actingAs($user)
            ->putJson('/api/v1/profile', [
                'notification_preferences' => [
                    'email_summaries' => 'maybe',
                ],
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['notification_preferences.email_summaries']);
    }

    public function test_user_resource_exposes_avatar_url_and_profile_avatar_streams_private_file(): void
    {
        Storage::fake('private');
        Storage::disk('private')->put('avatars/me.png', 'fake image bytes');

        $user = $this->makeUser();
        $user->update(['avatar_path' => 'avatars/me.png']);
        Plan::create([
            'code' => 'free',
            'name' => 'Free',
            'price_cents' => 0,
            'interval' => 'monthly',
            'features' => ['uploads_per_month' => 3],
        ]);

        $this->actingAs($user)
            ->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('user.avatar_url', url('/api/v1/profile/avatar'));

        $response = $this->actingAs($user)
            ->get('/api/v1/profile/avatar')
            ->assertOk();

        $this->assertSame('fake image bytes', $response->streamedContent());
    }

    public function test_auth_me_returns_upload_usage_keys(): void
    {
        $user = $this->makeUser();
        Plan::create([
            'code' => 'free',
            'name' => 'Free',
            'price_cents' => 0,
            'interval' => 'monthly',
            'features' => ['uploads_per_week' => 5],
        ]);
        foreach ([1, 2] as $slot) {
            \App\Models\LectureQuotaSlot::create([
                'user_id' => $user->id,
                'week_start' => app(\App\Services\UploadQuota::class)->weekStart()->toDateString(),
                'slot' => $slot,
            ]);
        }

        $this->actingAs($user)
            ->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('usage.uploads_used', 2)
            ->assertJsonPath('usage.uploads_limit', 5)
            ->assertJsonPath('usage.remaining', 3)
            ->assertJsonMissingPath('usage.used')
            ->assertJsonMissingPath('usage.limit');
    }

    public function test_list_endpoints_use_data_envelopes(): void
    {
        $user = $this->makeUser();
        Plan::create([
            'code' => 'free',
            'name' => 'Free',
            'price_cents' => 0,
            'interval' => 'monthly',
            'features' => ['uploads_per_month' => 3],
        ]);
        $this->makeCourse($user);
        $this->makeBook($user);
        $this->makeSummary($user);
        $this->makeDeck($user);
        $user->folders()->create(['name' => 'Highlights']);
        $user->quizzes()->create(['title' => 'Quiz', 'status' => 'ready']);

        foreach ([
            '/api/v1/plans' => 'plans',
            '/api/v1/courses' => 'courses',
            '/api/v1/books' => 'books',
            '/api/v1/summaries' => 'summaries',
            '/api/v1/decks' => 'decks',
            '/api/v1/folders' => 'folders',
            '/api/v1/quizzes' => 'quizzes',
        ] as $path => $oldKey) {
            $request = in_array($path, ['/api/v1/plans'], true)
                ? $this->getJson($path)
                : $this->actingAs($user)->getJson($path);

            $request->assertOk()
                ->assertJsonStructure(['data'])
                ->assertJsonMissingPath($oldKey);
        }
    }

    public function test_cors_preflight_allows_lovable_and_localhost_origins(): void
    {
        foreach ([
            'https://talilmi-learn-flow.lovable.app',
            'https://id-preview--12e7e53e-f70e-41a3-8749-356868730003.lovable.app',
            'http://localhost:8080',
        ] as $origin) {
            $response = $this->withHeaders([
                'Origin' => $origin,
                'Access-Control-Request-Method' => 'PUT',
                'Access-Control-Request-Headers' => 'Authorization, Content-Type',
            ])->options('/api/v1/profile')
                ->assertNoContent()
                ->assertHeader('Access-Control-Allow-Origin', $origin)
                ->assertHeader('Access-Control-Allow-Methods', 'GET, HEAD, POST, PUT, PATCH, DELETE, OPTIONS');

            $allowedHeaders = $response->headers->get('Access-Control-Allow-Headers');

            $this->assertStringContainsString('authorization', $allowedHeaders);
            $this->assertStringContainsString('content-type', $allowedHeaders);
        }
    }
}
