<?php

namespace Tests\Unit;

use App\Services\FileService;
use ReflectionMethod;
use Tests\TestCase;

class FileServiceTest extends TestCase
{
    public function test_it_normalizes_m4a_container_mime_for_ai_uploads(): void
    {
        $this->assertSame('audio/mp4', $this->normalizeAudioMimeType('m4a', 'audio/x-m4a'));
        $this->assertSame('audio/mp4', $this->normalizeAudioMimeType('m4a', 'video/mp4'));
        $this->assertSame('audio/mpeg', $this->normalizeAudioMimeType('mp3', 'audio/mp3'));
        $this->assertSame('audio/mpeg', $this->normalizeAudioMimeType('mpga', 'audio/mpeg'));
        $this->assertSame('audio/webm', $this->normalizeAudioMimeType('webm', 'audio/webm'));
        $this->assertSame('video/mp4', $this->normalizeAudioMimeType('mp4', 'video/mp4'));
    }

    public function test_it_rejects_unknown_audio_mime_types(): void
    {
        $this->assertNull($this->normalizeAudioMimeType('m4a', 'application/octet-stream'));
    }

    private function normalizeAudioMimeType(string $extension, string $mimeType): ?string
    {
        $method = new ReflectionMethod(FileService::class, 'normalizeAudioMimeType');
        $method->setAccessible(true);

        return $method->invoke(new FileService, $extension, $mimeType);
    }
}
