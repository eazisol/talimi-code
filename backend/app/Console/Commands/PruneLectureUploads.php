<?php

namespace App\Console\Commands;

use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Sweeps chunked lecture uploads that were opened but never completed.
 *
 * A student who closes the tab mid-upload leaves their parts behind, and nothing else
 * deletes them — only a successful `complete` removes a directory. Without this, staged
 * audio accumulates on the private disk indefinitely.
 */
class PruneLectureUploads extends Command
{
    protected $signature = 'lectures:prune-uploads
                            {--hours= : Override the configured age threshold}
                            {--dry-run : List what would be removed without deleting}';

    protected $description = 'Delete unfinished chunked lecture uploads older than the configured TTL';

    private const ROOT = 'chunked-uploads';

    public function handle(): int
    {
        $hours = (int) ($this->option('hours') ?? config('services.lectures.upload_ttl_hours', 24));
        $cutoff = CarbonImmutable::now()->subHours(max(1, $hours));
        $disk = Storage::disk('private');
        $dryRun = (bool) $this->option('dry-run');

        $removed = 0;
        $bytes = 0;

        // chunked-uploads/{userId}/{uploadId}
        foreach ($disk->directories(self::ROOT) as $userDirectory) {
            foreach ($disk->directories($userDirectory) as $uploadDirectory) {
                if (! $this->isStale($uploadDirectory, $cutoff)) {
                    continue;
                }

                foreach ($disk->files($uploadDirectory) as $file) {
                    $bytes += (int) $disk->size($file);
                }

                if (! $dryRun) {
                    $disk->deleteDirectory($uploadDirectory);
                }

                $removed++;
                $this->line(($dryRun ? 'Would remove ' : 'Removed ') . $uploadDirectory);
            }

            // Tidy up a user folder once its last upload is gone.
            if (! $dryRun && $disk->directories($userDirectory) === [] && $disk->files($userDirectory) === []) {
                $disk->deleteDirectory($userDirectory);
            }
        }

        $this->info(sprintf(
            '%s %d abandoned upload(s), %s MB.',
            $dryRun ? 'Found' : 'Pruned',
            $removed,
            number_format($bytes / 1024 / 1024, 1),
        ));

        return self::SUCCESS;
    }

    /**
     * An upload is stale once its manifest is older than the cutoff. A directory with no
     * readable manifest is treated as stale too: it can never be completed.
     */
    private function isStale(string $uploadDirectory, CarbonImmutable $cutoff): bool
    {
        $disk = Storage::disk('private');
        $manifestPath = $uploadDirectory . '/manifest.json';

        if (! $disk->exists($manifestPath)) {
            return true;
        }

        $manifest = json_decode((string) $disk->get($manifestPath), true);
        $createdAt = is_array($manifest) ? ($manifest['created_at'] ?? null) : null;

        if (! is_string($createdAt)) {
            return true;
        }

        try {
            return CarbonImmutable::parse($createdAt)->lessThan($cutoff);
        } catch (\Throwable) {
            return true;
        }
    }
}
