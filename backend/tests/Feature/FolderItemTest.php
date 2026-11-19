<?php

namespace Tests\Feature;

use App\Models\Course;
use App\Models\Folder;
use App\Models\FolderItem;
use App\Models\Lecture;
use App\Models\Summary;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FolderItemTest extends TestCase
{
    use RefreshDatabase;

    private function makeUser(string $email): User
    {
        return User::create([
            'name' => 'Test User',
            'email' => $email,
            'password' => 'password',
        ]);
    }

    private function makeSummary(User $user): Summary
    {
        $course = Course::create(['user_id' => $user->id, 'name' => 'Anatomy']);

        $lecture = Lecture::create([
            'user_id' => $user->id,
            'course_id' => $course->id,
            'title' => 'Lecture 1',
            'lecture_no' => 1,
            'audio_path' => 'audio/one.mp3',
            'audio_mime' => 'audio/mpeg',
            'audio_size' => 1024,
        ]);

        return Summary::create([
            'lecture_id' => $lecture->id,
            'title' => 'Lecture 1 Summary',
            'content_markdown' => '# Notes',
            'language' => 'en',
            'model' => 'gpt-test',
        ]);
    }

    public function test_it_creates_an_item_linked_to_a_summary(): void
    {
        $user = $this->makeUser('owner@example.com');
        $folder = $user->folders()->create(['name' => 'Highlights']);
        $summary = $this->makeSummary($user);

        $response = $this->actingAs($user)->postJson("/api/v1/folders/{$folder->id}/items", [
            'summary_id' => $summary->id,
            'text' => 'The mitochondria is the powerhouse of the cell.',
            'source' => $summary->title,
        ]);

        $response->assertStatus(201)
            ->assertJsonStructure([
                'item' => ['id', 'folder_id', 'summary_id', 'text', 'source', 'created_at'],
            ])
            ->assertJsonPath('item.folder_id', $folder->id)
            ->assertJsonPath('item.summary_id', $summary->id);

        $this->assertDatabaseHas('folder_items', [
            'folder_id' => $folder->id,
            'summary_id' => $summary->id,
            'source' => $summary->title,
        ]);
    }

    public function test_it_creates_a_standalone_item_without_a_summary(): void
    {
        $user = $this->makeUser('owner@example.com');
        $folder = $user->folders()->create(['name' => 'Highlights']);

        $response = $this->actingAs($user)->postJson("/api/v1/folders/{$folder->id}/items", [
            'text' => 'A free-text note.',
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('item.summary_id', null)
            ->assertJsonPath('item.source', null);
    }

    public function test_it_requires_text(): void
    {
        $user = $this->makeUser('owner@example.com');
        $folder = $user->folders()->create(['name' => 'Highlights']);

        $this->actingAs($user)
            ->postJson("/api/v1/folders/{$folder->id}/items", [])
            ->assertStatus(422)
            ->assertJsonStructure(['message', 'errors' => ['text']]);
    }

    public function test_it_rejects_a_summary_owned_by_another_user(): void
    {
        $user = $this->makeUser('owner@example.com');
        $other = $this->makeUser('other@example.com');
        $folder = $user->folders()->create(['name' => 'Highlights']);
        $foreignSummary = $this->makeSummary($other);

        $this->actingAs($user)
            ->postJson("/api/v1/folders/{$folder->id}/items", [
                'summary_id' => $foreignSummary->id,
                'text' => 'Snippet',
            ])
            ->assertStatus(422)
            ->assertJsonStructure(['message', 'errors' => ['summary_id']]);
    }

    public function test_it_rejects_a_summary_of_an_archived_lecture(): void
    {
        $user = $this->makeUser('owner@example.com');
        $folder = $user->folders()->create(['name' => 'Highlights']);
        $summary = $this->makeSummary($user);
        $summary->lecture->delete();

        $this->actingAs($user)
            ->postJson("/api/v1/folders/{$folder->id}/items", [
                'summary_id' => $summary->id,
                'text' => 'Snippet',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('summary_id');

        $this->assertDatabaseCount('folder_items', 0);
    }

    public function test_it_rejects_adding_to_another_users_folder(): void
    {
        $user = $this->makeUser('owner@example.com');
        $other = $this->makeUser('other@example.com');
        $foreignFolder = $other->folders()->create(['name' => 'Theirs']);

        $this->actingAs($user)
            ->postJson("/api/v1/folders/{$foreignFolder->id}/items", ['text' => 'Snippet'])
            ->assertStatus(404);

        $this->assertDatabaseCount('folder_items', 0);
    }

    public function test_it_requires_authentication_to_create(): void
    {
        $user = $this->makeUser('owner@example.com');
        $folder = $user->folders()->create(['name' => 'Highlights']);

        $this->postJson("/api/v1/folders/{$folder->id}/items", ['text' => 'Snippet'])
            ->assertStatus(401);
    }

    public function test_it_deletes_an_item(): void
    {
        $user = $this->makeUser('owner@example.com');
        $folder = $user->folders()->create(['name' => 'Highlights']);
        $item = $folder->items()->create(['text' => 'Snippet']);

        $this->actingAs($user)
            ->deleteJson("/api/v1/folder-items/{$item->id}")
            ->assertStatus(200)
            ->assertJson(['message' => 'Item deleted']);

        $this->assertDatabaseMissing('folder_items', ['id' => $item->id]);
    }

    public function test_it_does_not_delete_another_users_item(): void
    {
        $user = $this->makeUser('owner@example.com');
        $other = $this->makeUser('other@example.com');
        $foreignFolder = $other->folders()->create(['name' => 'Theirs']);
        $item = $foreignFolder->items()->create(['text' => 'Snippet']);

        $this->actingAs($user)
            ->deleteJson("/api/v1/folder-items/{$item->id}")
            ->assertStatus(404);

        $this->assertDatabaseHas('folder_items', ['id' => $item->id]);
    }

    public function test_it_requires_authentication_to_delete(): void
    {
        $user = $this->makeUser('owner@example.com');
        $folder = $user->folders()->create(['name' => 'Highlights']);
        $item = $folder->items()->create(['text' => 'Snippet']);

        $this->deleteJson("/api/v1/folder-items/{$item->id}")->assertStatus(401);
    }

    public function test_folder_show_returns_its_items(): void
    {
        $user = $this->makeUser('owner@example.com');
        $folder = $user->folders()->create(['name' => 'Highlights']);
        $item = $folder->items()->create(['text' => 'Snippet']);

        $this->actingAs($user)
            ->getJson("/api/v1/folders/{$folder->id}")
            ->assertStatus(200)
            ->assertJsonPath('folder.items.0.id', $item->id)
            ->assertJsonPath('folder.items_count', 1);
    }

    public function test_move_summary_endpoint_still_works(): void
    {
        $user = $this->makeUser('owner@example.com');
        $folder = $user->folders()->create(['name' => 'Highlights']);
        $summary = $this->makeSummary($user);

        $this->actingAs($user)
            ->postJson("/api/v1/summaries/{$summary->id}/move", ['folder_id' => $folder->id])
            ->assertStatus(200)
            ->assertJson(['message' => 'Summary moved']);

        $this->assertDatabaseHas('folder_items', [
            'folder_id' => $folder->id,
            'summary_id' => $summary->id,
            'source' => 'course',
        ]);
    }
}
