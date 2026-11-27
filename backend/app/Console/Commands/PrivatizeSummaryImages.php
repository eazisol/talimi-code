<?php

namespace App\Console\Commands;

use App\Support\SummaryHtmlGuard;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * One-off, idempotent: moves summary images that an earlier release stored on the PUBLIC disk (reachable by
 * URL) to the private disk. Stored summary HTML needs no change: every spelling of an image path resolves to
 * the same key, and the API signs it on the way out.
 *
 *   php artisan summaries:privatize-images            (dry run: counts only)
 *   php artisan summaries:privatize-images --apply
 */
class PrivatizeSummaryImages extends Command
{
    protected $signature = 'summaries:privatize-images {--apply : Move the files (default is a dry run)}';

    protected $description = 'Move summary images from the public disk to the private disk';

    public function handle(): int
    {
        $public = Storage::disk('public');
        $private = Storage::disk('local');
        $found = 0;
        $moved = 0;
        $skipped = 0;

        foreach ($public->allFiles(SummaryHtmlGuard::DIRECTORY) as $path) {
            $found++;
            $key = substr($path, strlen(SummaryHtmlGuard::DIRECTORY) + 1);
            if (! preg_match('#^\d+/[A-Za-z0-9\-]+\.(png|jpe?g|gif|webp)$#i', $key)) {
                $skipped++; // not one of ours (e.g. a stray file): leave it alone

                continue;
            }
            if (! $this->option('apply')) {
                continue;
            }
            if ($private->exists($path)) {
                $public->delete($path); // already copied by an earlier run

                $moved++;

                continue;
            }
            $stream = $public->readStream($path);
            if ($stream && $private->writeStream($path, $stream)) {
                $public->delete($path);
                $moved++;
            } else {
                $skipped++;
            }
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        $this->info(($this->option('apply') ? 'Moved' : 'Would move').": {$found} found, {$moved} moved, {$skipped} skipped.");
        if (! $this->option('apply') && $found > 0) {
            $this->line('Run again with --apply to move them.');
        }

        return self::SUCCESS;
    }
}
