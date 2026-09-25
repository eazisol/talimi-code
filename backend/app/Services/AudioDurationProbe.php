<?php

namespace App\Services;

use getID3;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;

/**
 * Reads how long a recording is, straight from the uploaded file, so plan limits
 * on lecture length are enforced by the server rather than trusted from the client.
 */
class AudioDurationProbe
{
    /** Length in whole seconds, or null when the container carries no usable timing. */
    public function seconds(UploadedFile|string $file): ?int
    {
        $path = $file instanceof UploadedFile ? $file->getRealPath() : $file;

        if (! $path || ! is_file($path)) {
            return null;
        }

        try {
            $info = (new getID3)->analyze($path);
        } catch (\Throwable $e) {
            Log::warning('Audio duration probe failed', ['error' => $e->getMessage()]);

            return null;
        }

        $seconds = $info['playtime_seconds'] ?? null;

        if (! is_numeric($seconds) || $seconds <= 0) {
            return null;
        }

        return (int) ceil((float) $seconds);
    }
}
