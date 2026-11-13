<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\FlashcardDeck;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** AUD-P2-003: student list endpoints are bounded, backward compatibly. */
class B5InfraListCapTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create(['role' => 'student']);
        Sanctum::actingAs($this->user);
    }

    private function courses(int $n, ?User $owner = null): void
    {
        for ($i = 1; $i <= $n; $i++) {
            Course::create(['user_id' => ($owner ?? $this->user)->id, 'name' => sprintf('Course %03d', $i)]);
        }
    }

    public function test_default_response_is_unchanged_below_the_cap(): void
    {
        $this->courses(12);

        $this->getJson('/api/v1/courses')->assertOk()->assertJsonCount(12, 'data');
    }

    public function test_cap_bounds_an_unbounded_list(): void
    {
        config(['app.list_max_items' => 5]);
        $this->courses(12);

        $res = $this->getJson('/api/v1/courses')->assertOk();
        $this->assertCount(5, $res->json('data'));
        $this->assertSame('Course 001', $res->json('data.0.name'));
    }

    public function test_optional_limit_and_offset_page_through_and_are_clamped(): void
    {
        config(['app.list_max_items' => 10]);
        $this->courses(12);

        $page2 = $this->getJson('/api/v1/courses?limit=4&offset=4')->assertOk();
        $this->assertSame(['Course 005', 'Course 006', 'Course 007', 'Course 008'], array_column($page2->json('data'), 'name'));

        $this->getJson('/api/v1/courses?limit=999')->assertOk()->assertJsonCount(10, 'data');
        $this->getJson('/api/v1/courses?limit=abc')->assertOk()->assertJsonCount(10, 'data');
        $this->getJson('/api/v1/courses?limit=0')->assertOk()->assertJsonCount(1, 'data');
        $this->getJson('/api/v1/courses?offset=-3')->assertOk()->assertJsonCount(10, 'data');
    }

    public function test_paging_never_leaks_another_users_rows(): void
    {
        $other = User::factory()->create(['role' => 'student']);
        $this->courses(3, $other);
        $this->courses(2);

        $this->getJson('/api/v1/courses?limit=50')->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_other_student_list_endpoints_honour_the_cap(): void
    {
        config(['app.list_max_items' => 2]);
        for ($i = 0; $i < 4; $i++) {
            FlashcardDeck::create(['user_id' => $this->user->id, 'name' => 'Deck '.$i]);
        }

        $this->getJson('/api/v1/decks')->assertOk()->assertJsonCount(2, 'data');

        foreach (['/api/v1/summaries', '/api/v1/books', '/api/v1/quizzes', '/api/v1/glossary', '/api/v1/sessions'] as $url) {
            $this->getJson($url.'?limit=1')->assertOk()->assertJsonStructure(['data']);
        }
    }

    public function test_unauthenticated_lists_still_401(): void
    {
        $this->refreshApplication();

        $this->getJson('/api/v1/courses?limit=1')->assertUnauthorized();
    }
}
