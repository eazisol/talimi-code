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

/**
 * POST /summaries/{id}/move. The UI sends only course_id (re-file the summary's
 * lecture under another course); a folder-only body files it into a folder.
 * Extends CrossUserOwnershipTest's move cases.
 */
class SummaryMoveTest extends TestCase
{
    use RefreshDatabase;

    private User $alice;

    private User $bob;

    protected function setUp(): void
    {
        parent::setUp();
        $this->alice = User::create(['name' => 'Alice', 'email' => 'alice@example.com', 'password' => 'password']);
        $this->bob = User::create(['name' => 'Bob', 'email' => 'bob@example.com', 'password' => 'password']);
    }

    private function course(User $user, string $name = 'Course'): Course
    {
        return Course::create(['user_id' => $user->id, 'name' => $name]);
    }

    private function folder(User $user, string $name = 'Folder'): Folder
    {
        return Folder::create(['user_id' => $user->id, 'name' => $name]);
    }

    private function summary(User $user): Summary
    {
        $lecture = Lecture::create([
            'user_id' => $user->id,
            'course_id' => $this->course($user, 'Origin')->id,
            'title' => 'Lecture 1',
            'lecture_no' => 1,
            'audio_path' => 'audio/one.mp3',
            'audio_mime' => 'audio/mpeg',
            'audio_size' => 1024,
        ]);

        return Summary::create([
            'lecture_id' => $lecture->id,
            'title' => 'Summary',
            'content_markdown' => '# Notes',
            'language' => 'en',
            'model' => 'gpt-test',
        ]);
    }

    private function move(?User $as, int|string $id, array $body)
    {
        $request = $as ? $this->actingAs($as) : $this;

        return $request->postJson("/api/v1/summaries/{$id}/move", $body);
    }

    private function courseOf(Summary $summary): int
    {
        return (int) Lecture::find($summary->lecture_id)->course_id;
    }

    // ------------------------------------------------------------- positive

    public function test_course_only_move_reassigns_the_lectures_course(): void
    {
        $summary = $this->summary($this->alice);
        $target = $this->course($this->alice, 'Target');

        $this->move($this->alice, $summary->id, ['course_id' => $target->id])->assertOk();

        $this->assertSame($target->id, $this->courseOf($summary));
        $this->assertSame(0, FolderItem::count());
    }

    public function test_course_id_may_be_sent_as_a_numeric_string(): void
    {
        $summary = $this->summary($this->alice);
        $target = $this->course($this->alice, 'Target');

        $this->move($this->alice, $summary->id, ['course_id' => (string) $target->id])->assertOk();

        $this->assertSame($target->id, $this->courseOf($summary));
    }

    public function test_folder_only_move_files_it_and_leaves_the_course_alone(): void
    {
        $summary = $this->summary($this->alice);
        $origin = $this->courseOf($summary);
        $folder = $this->folder($this->alice);

        $this->move($this->alice, $summary->id, ['folder_id' => $folder->id])->assertOk();

        $this->assertDatabaseHas('folder_items', ['summary_id' => $summary->id, 'folder_id' => $folder->id]);
        $this->assertSame($origin, $this->courseOf($summary));
    }

    public function test_both_course_and_folder_apply_together(): void
    {
        $summary = $this->summary($this->alice);
        $target = $this->course($this->alice, 'Target');
        $folder = $this->folder($this->alice);

        $this->move($this->alice, $summary->id, ['course_id' => $target->id, 'folder_id' => $folder->id])->assertOk();

        $this->assertSame($target->id, $this->courseOf($summary));
        $this->assertDatabaseHas('folder_items', ['summary_id' => $summary->id, 'folder_id' => $folder->id]);
    }

    public function test_a_null_sibling_is_ignored_when_the_other_id_is_valid(): void
    {
        $summary = $this->summary($this->alice);
        $target = $this->course($this->alice, 'Target');
        $folder = $this->folder($this->alice);

        $this->move($this->alice, $summary->id, ['course_id' => $target->id, 'folder_id' => null])->assertOk();
        $this->assertSame(0, FolderItem::count());

        $this->move($this->alice, $summary->id, ['course_id' => null, 'folder_id' => $folder->id])->assertOk();
        $this->assertSame(1, FolderItem::count());
        $this->assertSame($target->id, $this->courseOf($summary));
    }

    public function test_moving_to_another_folder_repoints_the_single_row(): void
    {
        $summary = $this->summary($this->alice);
        $one = $this->folder($this->alice, 'One');
        $two = $this->folder($this->alice, 'Two');

        $this->move($this->alice, $summary->id, ['folder_id' => $one->id])->assertOk();
        $this->move($this->alice, $summary->id, ['folder_id' => $two->id])->assertOk();

        $this->assertSame(1, FolderItem::where('summary_id', $summary->id)->count());
        $this->assertDatabaseHas('folder_items', ['summary_id' => $summary->id, 'folder_id' => $two->id]);
    }

    public function test_repeating_the_same_move_is_idempotent(): void
    {
        $summary = $this->summary($this->alice);
        $target = $this->course($this->alice, 'Target');
        $folder = $this->folder($this->alice);
        $body = ['course_id' => $target->id, 'folder_id' => $folder->id];

        $this->move($this->alice, $summary->id, $body)->assertOk();
        $this->move($this->alice, $summary->id, $body)->assertOk();

        $this->assertSame(1, FolderItem::where('summary_id', $summary->id)->count());
        $this->assertSame($target->id, $this->courseOf($summary));
    }

    // ------------------------------------------------------------- negative

    public function test_empty_null_and_malformed_bodies_are_clean_422s(): void
    {
        $summary = $this->summary($this->alice);
        $origin = $this->courseOf($summary);

        foreach ([
            [],
            ['course_id' => null, 'folder_id' => null],
            ['course_id' => 0],
            ['folder_id' => 0],
            ['course_id' => 'abc'],
            ['folder_id' => 'abc'],
            ['course_id' => [1]],
            ['folder_id' => ['x' => 1]],
            ['course_id' => 1.5],
        ] as $body) {
            $this->move($this->alice, $summary->id, $body)->assertStatus(422);
        }

        $this->assertSame(0, FolderItem::count());
        $this->assertSame($origin, $this->courseOf($summary));
    }

    // ----------------------------------------------------------- cross-user

    public function test_another_users_summary_is_404_and_unchanged(): void
    {
        $summary = $this->summary($this->bob);
        $origin = $this->courseOf($summary);

        $this->move($this->alice, $summary->id, ['course_id' => $this->course($this->alice)->id])->assertNotFound();
        $this->move($this->alice, $summary->id, ['folder_id' => $this->folder($this->alice)->id])->assertNotFound();

        $this->assertSame($origin, $this->courseOf($summary));
        $this->assertSame(0, FolderItem::count());
    }

    public function test_missing_summary_is_404(): void
    {
        $this->move($this->alice, 999999, ['folder_id' => $this->folder($this->alice)->id])->assertNotFound();
        $this->move($this->alice, 999999, ['course_id' => $this->course($this->alice)->id])->assertNotFound();
    }

    public function test_foreign_course_or_folder_is_422_and_changes_nothing(): void
    {
        $summary = $this->summary($this->alice);
        $origin = $this->courseOf($summary);

        $this->move($this->alice, $summary->id, ['course_id' => $this->course($this->bob)->id])
            ->assertStatus(422)->assertJsonValidationErrors('course_id');
        $this->move($this->alice, $summary->id, ['folder_id' => $this->folder($this->bob)->id])
            ->assertStatus(422)->assertJsonValidationErrors('folder_id');
        // Valid folder + foreign course must not half-apply.
        $this->move($this->alice, $summary->id, [
            'course_id' => $this->course($this->bob)->id, 'folder_id' => $this->folder($this->alice)->id,
        ])->assertStatus(422);

        $this->assertSame($origin, $this->courseOf($summary));
        $this->assertSame(0, FolderItem::count());
    }

    public function test_foreign_summary_with_own_folder_does_not_touch_the_foreign_summary(): void
    {
        $summary = $this->summary($this->bob);

        $this->move($this->alice, $summary->id, ['folder_id' => $this->folder($this->alice)->id])->assertNotFound();

        $this->assertSame(0, FolderItem::count());
    }

    public function test_unauthenticated_is_401(): void
    {
        $summary = $this->summary($this->alice);

        $this->move(null, $summary->id, ['course_id' => 1])->assertUnauthorized();
        $this->move(null, $summary->id, [])->assertUnauthorized();
    }
}
