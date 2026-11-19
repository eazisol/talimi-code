<?php

namespace App\Services;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class FileService
{
    private const ALLOWED_MIMES = [
        'audio/mpeg', 'audio/wav', 'audio/mp4', 'audio/aac', 'audio/ogg',
        'audio/x-m4a', 'audio/mp3', 'audio/x-wav', 'audio/ogg',
        'audio/webm', 'video/mp4', 'video/webm', 'application/ogg',
    ];

    private const ALLOWED_EXTENSIONS = ['mp3', 'mp4', 'mpeg', 'mpga', 'm4a', 'wav', 'webm', 'aac', 'ogg'];
    private const OPENAI_TRANSCRIPTION_EXTENSIONS = ['mp3', 'mp4', 'mpeg', 'mpga', 'm4a', 'wav', 'webm'];
    private const MAX_FILE_SIZE_FALLBACK = 150 * 1024 * 1024; // 150MB
    private const NORMALIZED_AUDIO_MIMES = [
        'mp3' => 'audio/mpeg',
        'mpeg' => 'audio/mpeg',
        'mpga' => 'audio/mpeg',
        'wav' => 'audio/wav',
        'm4a' => 'audio/mp4',
        'aac' => 'audio/aac',
        'ogg' => 'audio/ogg',
    ];

    /** MIME types the lecture upload pipeline accepts (Drive import reuses this list). */
    public static function lectureAudioMimes(): array
    {
        return array_values(array_unique(self::ALLOWED_MIMES));
    }

    /** File extensions the lecture upload pipeline accepts. */
    public static function lectureAudioExtensions(): array
    {
        return self::ALLOWED_EXTENSIONS;
    }

    public function validateAudioFile(UploadedFile $file): array
    {
        $errors = [];

        // Check file extension
        $extension = strtolower($file->getClientOriginalExtension());
        if (!in_array($extension, self::ALLOWED_EXTENSIONS)) {
            $errors[] = 'Invalid file extension. Allowed: ' . implode(', ', self::ALLOWED_EXTENSIONS);
        }

        // Check MIME type using finfo
        $mimeType = $this->detectedMimeType($file);

        if (!$this->normalizeAudioMimeType($extension, $mimeType)) {
            $errors[] = 'Invalid MIME type: ' . $mimeType;
        }

        // Check file size
        $maxSize = $this->maxAudioFileSize();
        if ($file->getSize() > $maxSize) {
            $errors[] = 'File size exceeds maximum allowed (' . $this->formatBytes($maxSize) . ')';
        }

        if ($this->usesOpenAiTranscription()) {
            $maxOpenAiSize = (int) config('services.openai.transcribe_max_file_size', 25 * 1024 * 1024);

            if (!in_array($extension, self::OPENAI_TRANSCRIPTION_EXTENSIONS, true)) {
                $errors[] = 'OpenAI transcription supports MP3, MP4, MPEG, MPGA, M4A, WAV, and WEBM uploads in Talimi.';
            }

            if ($file->getSize() > $maxOpenAiSize) {
                $errors[] = 'OpenAI transcription accepts files up to 25 MB. Please upload a shorter or compressed audio file.';
            }
        }

        return $errors;
    }

    /** Largest lecture audio we accept, in bytes. */
    public function maxAudioFileSize(): int
    {
        return (int) config('services.lectures.max_upload_size', self::MAX_FILE_SIZE_FALLBACK);
    }

    public function storeAudioFile(UploadedFile $file): array
    {
        $extension = strtolower($file->getClientOriginalExtension());
        $path = 'lectures/' . date('Y/m') . '/' . Str::uuid() . '.' . $extension;

        $this->streamToPrivateDisk($file, $path);

        return [
            'path' => $path,
            'mime' => $this->normalizeAudioMimeType($extension, $this->detectedMimeType($file)) ?? $file->getMimeType(),
            'size' => $file->getSize(),
        ];
    }

    public function storeBookFile(UploadedFile $file): array
    {
        $extension = strtolower($file->getClientOriginalExtension());
        $path = 'books/' . date('Y/m') . '/' . Str::uuid() . '.' . $extension;

        $this->streamToPrivateDisk($file, $path);

        return [
            'path' => $path,
            'mime' => $file->getMimeType(),
            'size' => $file->getSize(),
        ];
    }

    /** Copies the upload across in a stream so a 150MB lecture never lands in memory. */
    private function streamToPrivateDisk(UploadedFile $file, string $path): void
    {
        $handle = fopen($file->getRealPath(), 'rb');

        if ($handle === false) {
            throw new \RuntimeException('Could not read the uploaded file.');
        }

        try {
            Storage::disk('private')->writeStream($path, $handle);
        } finally {
            if (is_resource($handle)) {
                fclose($handle);
            }
        }
    }

    private function formatBytes(int $bytes): string
    {
        return $bytes >= 1024 * 1024
            ? round($bytes / (1024 * 1024)) . 'MB'
            : round($bytes / 1024) . 'KB';
    }

    public function deleteFile(string $path): bool
    {
        if (Storage::disk('private')->exists($path)) {
            return Storage::disk('private')->delete($path);
        }
        return false;
    }

    public function getAudioDuration(UploadedFile $file): ?int
    {
        // This would require ffprobe, returning null as fallback
        // In production, you'd use a package like "php-ffmpeg/php-ffmpeg"
        return null;
    }

    private function detectedMimeType(UploadedFile $file): string
    {
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $mimeType = finfo_file($finfo, $file->getRealPath());
        finfo_close($finfo);

        return $mimeType ?: (string) $file->getMimeType();
    }

    private function normalizeAudioMimeType(string $extension, string $mimeType): ?string
    {
        $extension = strtolower($extension);

        if (!in_array($mimeType, self::ALLOWED_MIMES, true)) {
            return null;
        }

        return self::NORMALIZED_AUDIO_MIMES[$extension] ?? $mimeType;
    }

    private function usesOpenAiTranscription(): bool
    {
        return strtolower((string) config('services.summary_model', 'gemini')) === 'openai';
    }
}
