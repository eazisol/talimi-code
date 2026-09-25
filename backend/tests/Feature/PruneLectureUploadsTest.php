<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PruneLectureUploadsTest extends TestCase
{
    use RefreshDatabase;

    private function stageUpload(string $uploadId, ?string $createdAt): void
    {
        $directory = "chunked-uploads/7/{$uploadId}";

        if ($createdAt !== null) {
            Storage::disk('private')->put($directory . '/manifest.json', json_encode([
                'upload_id' => $uploadId,
                'user_id' => 7,
                'created_at' => $createdAt,
            ]));
        }

        Storage::disk('private')->put($directory . '/0.part', 'audio-bytes');
    }

    public function test_it_removes_abandoned_uploads_and_keeps_recent_ones(): void
    {
        Storage::fake('private');
        config()->set('services.lectures.upload_ttl_hours', 24);

        $this->stageUpload('stale', now()->subHours(30)->toIso8601String());
        $this->stageUpload('fresh', now()->subMinutes(10)->toIso8601String());
        // A directory whose manifest never landed can never be completed.
        $this->stageUpload('orphan', null);

        $this->artisan('lectures:prune-uploads')->assertSuccessful();

        $this->assertFalse(Storage::disk('private')->exists('chunked-uploads/7/stale/0.part'));
        $this->assertFalse(Storage::disk('private')->exists('chunked-uploads/7/orphan/0.part'));
        $this->assertTrue(Storage::disk('private')->exists('chunked-uploads/7/fresh/0.part'));
    }

    public function test_dry_run_reports_without_deleting(): void
    {
        Storage::fake('private');
        config()->set('services.lectures.upload_ttl_hours', 24);

        $this->stageUpload('stale', now()->subHours(30)->toIso8601String());

        $this->artisan('lectures:prune-uploads', ['--dry-run' => true])->assertSuccessful();

        $this->assertTrue(Storage::disk('private')->exists('chunked-uploads/7/stale/0.part'));
    }
}
