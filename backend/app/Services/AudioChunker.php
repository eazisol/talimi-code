<?php

namespace App\Services;

use Illuminate\Support\Facades\Process;
use RuntimeException;

/**
 * Thin FFmpeg/FFprobe wrapper for slicing long recordings. Binaries come from config/media.php (portable install, never PATH).
 * Commands are always argument arrays (no shell), and only the audio track is extracted, so a video upload is never sent as video.
 */
class AudioChunker
{
    public const MIME = 'audio/mp3';

    public function available(): bool
    {
        $ffmpeg = (string) config('media.ffmpeg.binary');
        $probe = (string) config('media.ffmpeg.probe');

        return $ffmpeg !== '' && $probe !== '' && is_file($ffmpeg) && is_file($probe);
    }

    /** Duration in seconds, or null when FFprobe is unavailable or cannot read the file. */
    public function duration(string $path): ?float
    {
        if (! $this->available()) {
            return null;
        }

        $result = Process::timeout(120)->run([
            (string) config('media.ffmpeg.probe'), '-v', 'error', '-show_entries', 'format=duration', '-of', 'default=noprint_wrappers=1:nokey=1', $path,
        ]);

        $seconds = trim($result->output());

        return $result->successful() && is_numeric($seconds) && (float) $seconds > 0 ? (float) $seconds : null;
    }

    /**
     * Length of the audio that really DECODES (a full decode pass without writing anything). A truncated or damaged upload keeps the
     * header length of the original while far less audio exists; a browser recording often has no header length at all. null = unknown.
     */
    public function decodedSeconds(string $path): ?float
    {
        if (! $this->available()) {
            return null;
        }

        $result = Process::timeout((int) config('media.ffmpeg.timeout', 900))->run([
            (string) config('media.ffmpeg.binary'), '-nostdin', '-hide_banner', '-v', 'error', '-stats', '-i', $path, '-vn', '-f', 'null', '-',
        ]);

        if (! preg_match_all('/time=(\d+):(\d{2}):(\d{2}(?:\.\d+)?)/', $result->errorOutput().$result->output(), $all, PREG_SET_ORDER)) {
            return null;
        }

        $last = end($all);
        $seconds = (int) $last[1] * 3600 + (int) $last[2] * 60 + (float) $last[3];

        return $seconds > 0 ? $seconds : null;
    }

    /** True when the file has a video stream (used by the video QA; the transcription itself only ever takes the audio track). */
    public function hasVideoStream(string $path): bool
    {
        if (! $this->available()) {
            return false;
        }

        $result = Process::timeout(120)->run([
            (string) config('media.ffmpeg.probe'), '-v', 'error', '-select_streams', 'v:0', '-show_entries', 'stream=codec_type', '-of', 'csv=p=0', $path,
        ]);

        return $result->successful() && str_contains($result->output(), 'video');
    }

    /**
     * Seconds of the file that are above the speech threshold (silencedetect). null = could not be analysed, which is never treated as silence.
     */
    public function speechSeconds(string $path, float $durationSeconds): ?float
    {
        if (! $this->available()) {
            return null;
        }

        $db = (int) config('media.transcription.silence_noise_db', -35);
        $result = Process::timeout(300)->run([
            (string) config('media.ffmpeg.binary'), '-nostdin', '-hide_banner', '-i', $path, '-af', "silencedetect=noise={$db}dB:d=0.3", '-f', 'null', '-',
        ]);

        if (! $result->successful()) {
            return null;
        }

        $log = $result->errorOutput().$result->output();
        $silent = 0.0;
        $open = null;

        foreach (preg_split('/\R/', $log) ?: [] as $line) {
            if (preg_match('/silence_start:\s*(-?[0-9.]+)/', $line, $m)) {
                $open = max(0.0, (float) $m[1]);
            } elseif (preg_match('/silence_end:\s*[0-9.]+\s*\|\s*silence_duration:\s*([0-9.]+)/', $line, $m)) {
                $silent += (float) $m[1];
                $open = null;
            }
        }

        // A silence that runs to the end of the file is reported without silence_end by some builds.
        if ($open !== null) {
            $silent += max(0.0, $durationSeconds - $open);
        }

        return max(0.0, $durationSeconds - $silent);
    }

    /**
     * Writes [$startSeconds, $startSeconds + $durationSeconds) of the audio track as mono 16 kHz 48 kbps MP3 (speech quality, small upload).
     *
     * @throws RuntimeException when FFmpeg fails or produces no file
     */
    public function extract(string $source, float $startSeconds, float $durationSeconds, string $target): void
    {
        if (! $this->available()) {
            throw new RuntimeException('FFmpeg is not configured');
        }

        $result = Process::timeout((int) config('media.ffmpeg.timeout', 900))->run([
            (string) config('media.ffmpeg.binary'), '-nostdin', '-v', 'error', '-y',
            '-ss', $this->seconds($startSeconds), '-t', $this->seconds($durationSeconds), '-i', $source,
            '-vn', '-ac', '1', '-ar', '16000', '-c:a', 'libmp3lame', '-b:a', '48k', $target,
        ]);

        if (! $result->successful() || ! is_file($target) || filesize($target) === 0) {
            @unlink($target);

            throw new RuntimeException('FFmpeg could not extract the audio chunk');
        }
    }

    private function seconds(float $value): string
    {
        return number_format(max(0, $value), 3, '.', '');
    }
}
