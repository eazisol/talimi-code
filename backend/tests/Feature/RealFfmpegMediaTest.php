<?php

namespace Tests\Feature;

use App\Enums\LectureStatus;
use App\Exceptions\AiRequestFailedException;
use App\Models\Course;
use App\Models\Lecture;
use App\Models\LectureTranscriptChunk;
use App\Models\User;
use App\Services\AudioChunker;
use App\Services\GeminiService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * REAL FFmpeg / FFprobe media tests. FFmpeg is never mocked here: media is generated with FFmpeg itself (WAV, MP3, M4A, WebM, MP4 with a
 * real video track, 30-120 minutes, with silence), then probed, split, silence-checked and merged by the production code.
 * Only Gemini is faked, from a ground-truth word timeline, so no paid request is made.
 *
 * Skipped unless a portable FFmpeg is configured:
 *   TALIMI_TEST_FFMPEG_DIR=<folder with ffmpeg and ffprobe>   (nothing is installed globally and PATH is not used)
 */
class RealFfmpegMediaTest extends TestCase
{
    use RefreshDatabase;

    private const WORD_SECONDS = 0.7; // does not divide 900 s, so words straddle chunk boundaries

    private string $ffmpeg;

    private string $ffprobe;

    private string $dir = "";

    /** @var array<int, array{start: float, end: float}> speech segments of the media under test (seconds) */
    private array $speech = [];

    /** @var array<int, array{duration: float, video: bool, codec: string}> every uploaded chunk as FFprobe sees it */
    private array $uploads = [];

    private int $interactionCalls = 0;

    private ?int $failCall = null;

    protected function setUp(): void
    {
        parent::setUp();

        $dir = (string) getenv('TALIMI_TEST_FFMPEG_DIR');
        $ext = PHP_OS_FAMILY === 'Windows' ? '.exe' : '';

        if ($dir === '' || ! is_file($dir.'/ffmpeg'.$ext) || ! is_file($dir.'/ffprobe'.$ext)) {
            $this->markTestSkipped('Set TALIMI_TEST_FFMPEG_DIR to a portable FFmpeg folder to run the real media tests.');
        }

        $this->ffmpeg = $dir.'/ffmpeg'.$ext;
        $this->ffprobe = $dir.'/ffprobe'.$ext;
        config()->set('media.ffmpeg.binary', $this->ffmpeg);
        config()->set('media.ffmpeg.probe', $this->ffprobe);
        config()->set('services.gemini.api_key', 'placeholder-key');
        config()->set('services.gemini.base_url', 'https://gemini.invalid');
        config()->set('services.gemini.transcribe_model', 'gemini-3.5-transcribe');
        config()->set('services.gemini.transcribe_fallback_models', '');
        Storage::fake('private');

        $this->dir = sys_get_temp_dir().'/talimi-media-'.uniqid();
        mkdir($this->dir, 0775, true);
    }

    protected function tearDown(): void
    {
        foreach ($this->dir === '' ? [] : (glob($this->dir.'/*') ?: []) as $file) {
            @unlink($file);
        }
        @rmdir($this->dir);

        parent::tearDown();
    }

    // ------------------------------------------------------------------------------------------------ media generation (real FFmpeg)

    private function exec(array $command, int $timeout = 900): string
    {
        $process = new Process($command, null, null, null, $timeout);
        $process->run();
        $this->assertTrue($process->isSuccessful(), implode(' ', array_slice($command, 0, 6)).' failed: '.$process->getErrorOutput());

        return $process->getOutput().$process->getErrorOutput();
    }

    /**
     * @param  array<int, array{0:string,1:float}>  $segments ['speech'|'silence', seconds]
     * @param  array<int, string>  $codec output arguments (codec, bitrate)
     */
    private function makeMedia(string $name, array $segments, array $codec, bool $video = false): string
    {
        $path = $this->dir.'/'.$name;
        $graph = [];
        $labels = '';
        $at = 0.0;
        $this->speech = [];

        foreach ($segments as $i => [$kind, $seconds]) {
            $graph[] = $kind === 'speech'
                ? "sine=frequency=300:sample_rate=16000:duration={$seconds},volume=0.5[a{$i}]"
                : "anullsrc=r=16000:cl=mono:d={$seconds}[a{$i}]";
            $labels .= "[a{$i}]";

            if ($kind === 'speech') {
                $this->speech[] = ['start' => $at, 'end' => $at + $seconds];
            }
            $at += $seconds;
        }

        $graph[] = $labels.'concat=n='.count($segments).':v=0:a=1[out]';
        $command = [$this->ffmpeg, '-nostdin', '-v', 'error', '-y'];

        if ($video) {
            array_push($command, '-f', 'lavfi', '-i', "testsrc2=size=64x64:rate=1:duration={$at}");
        }

        array_push($command, '-filter_complex', implode(';', $graph));
        $command = array_merge($command, $video ? ['-map', '0:v', '-map', '[out]'] : ['-map', '[out]'], ['-ac', '1', '-ar', '8000'], $codec, [$path]);
        $this->exec($command);

        return $path;
    }

    private function probe(string $path): array
    {
        $json = json_decode($this->exec([$this->ffprobe, '-v', 'error', '-show_entries', 'format=duration:stream=codec_type,codec_name', '-of', 'json', $path]), true);

        return [
            'duration' => (float) ($json['format']['duration'] ?? 0),
            'video' => collect($json['streams'] ?? [])->contains(fn ($s) => ($s['codec_type'] ?? '') === 'video'),
            'codec' => (string) collect($json['streams'] ?? [])->firstWhere('codec_type', 'audio')['codec_name'] ?? '',
        ];
    }

    // ------------------------------------------------------------------------------------------------ ground truth and the faked provider

    /** Words (w0, w1, ...) that are fully spoken inside one speech segment, at WORD_SECONDS each. */
    private function groundTruth(float $totalSeconds): array
    {
        $words = [];

        for ($i = 0; ($i + 1) * self::WORD_SECONDS <= $totalSeconds; $i++) {
            $s = $i * self::WORD_SECONDS;
            $e = $s + self::WORD_SECONDS;

            foreach ($this->speech as $seg) {
                if ($s >= $seg['start'] - 1e-6 && $e <= $seg['end'] + 1e-6) {
                    $words[$i] = "w{$i}";
                    break;
                }
            }
        }

        return $words;
    }

    /** What a perfect-but-boundary-blind transcriber returns for the window [from, to): whole words, plus cut fragments at both edges. */
    private function transcribeWindow(float $from, float $to): string
    {
        $out = [];

        foreach ($this->groundTruth($to + self::WORD_SECONDS) as $i => $word) {
            $s = $i * self::WORD_SECONDS;
            $e = $s + self::WORD_SECONDS;

            if ($e <= $from + 1e-6 || $s >= $to - 1e-6) {
                continue;
            }

            if ($s >= $from - 1e-6 && $e <= $to + 1e-6) {
                $out[] = $word;
            } elseif ($s < $from) {
                $out[] = substr($word, -2); // start cut mid-word
            } else {
                $out[] = substr($word, 0, 2); // end cut mid-word
            }
        }

        return implode(' ', $out);
    }

    private function fakeGemini(?float $wholeFileSeconds = null): void
    {
        $this->interactionCalls = 0;
        $this->uploads = [];
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::fake(function ($request) use ($wholeFileSeconds) {
            $url = $request->url();

            if (str_contains($url, '/upload/v1beta/files')) {
                return Http::response([], 200, ['X-Goog-Upload-URL' => 'https://gemini.invalid/upload-target']);
            }

            if (str_contains($url, 'upload-target')) {
                $copy = $this->dir.'/uploaded-'.count($this->uploads).'.bin';
                file_put_contents($copy, $request->body());
                $this->uploads[] = $this->probe($copy); // the real bytes the provider would receive
                @unlink($copy);

                return Http::response(['file' => ['name' => 'files/abc', 'uri' => 'https://gemini.invalid/files/abc', 'mimeType' => 'audio/mp3', 'state' => 'ACTIVE']]);
            }

            if (str_contains($url, '/v1beta/interactions')) {
                $this->interactionCalls++;

                if ($this->failCall === $this->interactionCalls) {
                    $this->failCall = null;
                    throw new ConnectionException('cURL error 28: Operation timed out');
                }

                $chunk = LectureTranscriptChunk::where('status', 'processing')->orderBy('start_ms')->first();

                if ($chunk === null) { // a single request for the whole file
                    $text = $this->transcribeWindow(0, $wholeFileSeconds ?? 1.0e9);
                } else {
                    $from = ($chunk->start_ms - $chunk->overlap_ms) / 1000;
                    $text = $this->transcribeWindow($from, $from + ($chunk->duration_ms + $chunk->overlap_ms) / 1000);
                }

                return Http::response(['output_text' => $text, 'usage' => ['total_input_tokens' => 1000, 'total_output_tokens' => 100, 'total_thought_tokens' => 0, 'total_tokens' => 1100]]);
            }

            return Http::response([], 200);
        });
    }

    private function lectureFor(string $mediaPath, ?int $declaredSeconds = null): Lecture
    {
        $user = User::create(['name' => 'U', 'email' => uniqid('u').'@example.com', 'password' => 'password']);
        $course = Course::create(['user_id' => $user->id, 'name' => 'Course']);
        $rel = 'audio/'.basename($mediaPath);
        Storage::disk('private')->put($rel, fopen($mediaPath, 'rb')); // streamed, a 15 MB file is never read into memory

        return Lecture::create([
            'user_id' => $user->id, 'course_id' => $course->id, 'title' => 'L', 'lecture_no' => 1, 'language' => 'en', 'audio_path' => $rel,
            'audio_mime' => 'audio/mpeg', 'audio_size' => filesize($mediaPath), 'duration_seconds' => $declaredSeconds ?? (int) $this->probe($mediaPath)['duration'],
            'status' => LectureStatus::Queued,
        ]);
    }

    // ------------------------------------------------------------------------------------------------ tests

    public static function formats(): array
    {
        return [
            'wav' => ['a.wav', ['-c:a', 'pcm_s16le'], false],
            'mp3' => ['a.mp3', ['-c:a', 'libmp3lame', '-b:a', '16k'], false],
            'm4a' => ['a.m4a', ['-c:a', 'aac', '-b:a', '24k'], false],
            'webm audio (opus)' => ['a.webm', ['-c:a', 'libopus', '-b:a', '16k'], false],
            'mp4 with a real video track' => ['a.mp4', ['-c:v', 'libx264', '-preset', 'ultrafast', '-crf', '40', '-pix_fmt', 'yuv420p', '-c:a', 'aac', '-b:a', '24k', '-shortest'], true],
            'webm with a real vp8 video track' => ['v.webm', ['-c:v', 'libvpx', '-deadline', 'realtime', '-b:v', '50k', '-c:a', 'libopus', '-b:a', '16k', '-shortest'], true],
        ];
    }

    #[DataProvider('formats')]
    public function test_every_format_is_probed_exactly_and_extracted_as_audio_only_mp3(string $name, array $codec, bool $video): void
    {
        $source = $this->makeMedia($name, [['speech', 40.0]], $codec, $video);
        $chunker = app(AudioChunker::class);

        $this->assertTrue($chunker->available());
        $this->assertEqualsWithDelta(40.0, $chunker->duration($source), 0.3);                    // duration validation against the real container
        $this->assertSame($video, $chunker->hasVideoStream($source));

        $target = $this->dir.'/chunk.mp3';
        $chunker->extract($source, 10.0, 12.5, $target);
        $info = $this->probe($target);

        $this->assertEqualsWithDelta(12.5, $info['duration'], 0.2);
        $this->assertFalse($info['video'], 'a video upload is never sent as video');
        $this->assertSame('mp3', $info['codec']);
        $this->assertGreaterThan(10.0, $chunker->speechSeconds($target, 12.5));                   // the tone counts as speech: not mistaken for silence
        $this->assertLessThan(0.5, $chunker->speechSeconds($this->makeMedia('s.mp3', [['silence', 5.0]], ['-c:a', 'libmp3lame', '-b:a', '16k']), 5.0));
    }

    public static function lengths(): array
    {
        return ['30 minutes' => [30], '60 minutes' => [60], '90 minutes' => [90], '120 minutes' => [120]];
    }

    #[DataProvider('lengths')]
    public function test_30_to_120_minute_media_is_transcribed_completely_without_loss_or_duplicates_and_silence_is_not_sent(int $minutes): void
    {
        $total = $minutes * 60.0;
        $silence = $minutes >= 60 ? 1260.0 : 120.0; // 21 minutes from second 600: covers chunk 2 (900-1800 s) and its 6 s lead completely
        $before = $minutes >= 60 ? 600.0 : floor(($total - $silence) / 2);
        $source = $this->makeMedia("l{$minutes}.mp3", [['speech', $before], ['silence', $silence], ['speech', $total - $silence - $before]], ['-c:a', 'libmp3lame', '-b:a', '16k']);
        $lecture = $this->lectureFor($source);
        $this->assertEqualsWithDelta($total, $lecture->duration_seconds, 1.0);

        $this->fakeGemini($total);
        $transcript = app(GeminiService::class)->transcribe($lecture);

        // Exact: every spoken word once, in order, nothing else.
        $this->assertSame(implode(' ', $this->groundTruth($total)), $transcript);

        if ($minutes <= 30) {
            // 30 minutes sits on the single-request limit (an encoder may add a fraction of a second): one request or two chunks, never more.
            $this->assertLessThanOrEqual(2, $this->interactionCalls);

            return;
        }

        $chunks = LectureTranscriptChunk::where('lecture_id', $lecture->id)->orderBy('start_ms')->get();
        $this->assertCount((int) ceil($total / 900), $chunks);                                   // 15 minute default chunks
        $this->assertTrue($chunks->every(fn ($c) => $c->duration_ms <= 1_800_000));              // never above the 30 minute maximum
        $silent = $chunks->where('silent', true);
        $this->assertGreaterThanOrEqual(1, $silent->count());                                    // real silencedetect found the silent chunk
        $this->assertSame($chunks->count() - $silent->count(), $this->interactionCalls);         // ...and it was never sent to the provider
        $this->assertSame($chunks->count(), $chunks->where('status', 'done')->count());          // silence did not fail the lecture
        $this->assertSame(0, $chunks->first()->overlap_ms);
        $this->assertSame(6000, $chunks->get(1)->overlap_ms);
        $this->assertSame(range(0, $chunks->count() - 1), array_keys($chunks->all()));           // ordered by timestamp

        foreach ($this->uploads as $upload) {                                                    // what the provider really received
            $this->assertSame('mp3', $upload['codec']);
            $this->assertFalse($upload['video']);
            $this->assertLessThanOrEqual(906.5, $upload['duration']);
            $this->assertGreaterThan(0.0, $upload['duration']);
        }
    }

    public function test_speech_crossing_every_chunk_boundary_is_neither_lost_nor_repeated(): void
    {
        $source = $this->makeMedia('cross.mp3', [['speech', 3700.0]], ['-c:a', 'libmp3lame', '-b:a', '16k']);
        $lecture = $this->lectureFor($source);
        $this->fakeGemini();

        $transcript = app(GeminiService::class)->transcribe($lecture);

        $words = explode(' ', $transcript);
        $this->assertSame(array_values($this->groundTruth(3700.0)), $words);
        $this->assertSame(count($words), count(array_unique($words)));                           // no repeated word
        $this->assertCount(5, LectureTranscriptChunk::where('lecture_id', $lecture->id)->get()); // 4 x 15 min + 100 s
    }

    public function test_a_real_mp4_video_is_transcribed_from_its_audio_track_only(): void
    {
        $source = $this->makeMedia('video.mp4', [['speech', 2400.0]], ['-c:v', 'libx264', '-preset', 'ultrafast', '-crf', '45', '-pix_fmt', 'yuv420p', '-c:a', 'aac', '-b:a', '24k', '-shortest'], true);
        $this->assertTrue(app(AudioChunker::class)->hasVideoStream($source));
        $lecture = $this->lectureFor($source);
        $lecture->update(['audio_mime' => 'video/mp4']);
        $this->fakeGemini();

        $transcript = app(GeminiService::class)->transcribe($lecture);

        $this->assertSame(implode(' ', $this->groundTruth(2400.0)), $transcript);
        $this->assertNotEmpty($this->uploads);
        foreach ($this->uploads as $upload) {
            $this->assertFalse($upload['video']);                                                // no video frames are ever uploaded or billed
        }
    }

    public function test_corrupted_media_fails_cleanly_without_any_provider_request(): void
    {
        $bad = $this->dir.'/broken.mp3';
        file_put_contents($bad, random_bytes(200_000));
        $this->assertNull(app(AudioChunker::class)->duration($bad));

        $lecture = $this->lectureFor($bad, 3600);
        $this->fakeGemini();

        try {
            app(GeminiService::class)->transcribe($lecture);
            $this->fail('expected a failure');
        } catch (AiRequestFailedException $e) {
            $this->assertStringContainsString('could not be split', $e->getMessage());
        }

        $this->assertSame(0, $this->interactionCalls);
        $this->assertSame(0, \App\Models\AiRequest::count());                                    // nothing sent, nothing billed
        $this->assertSame('extract_failed', LectureTranscriptChunk::where('lecture_id', $lecture->id)->orderBy('start_ms')->first()->failure_code);
    }

    public function test_a_truncated_file_uses_its_real_length_not_the_declared_one(): void
    {
        $full = $this->makeMedia('full.mp3', [['speech', 3600.0]], ['-c:a', 'libmp3lame', '-b:a', '16k']);
        $cut = $this->dir.'/cut.mp3';
        file_put_contents($cut, substr(file_get_contents($full), 0, (int) (filesize($full) * 0.4)));
        $real = app(AudioChunker::class)->duration($cut);
        $this->assertEqualsWithDelta(3600.0, $real, 30.0);                                       // the header lies: FFprobe alone would plan 4 chunks
        $this->assertEqualsWithDelta(1440.0, app(AudioChunker::class)->decodedSeconds($cut), 30.0);  // a decode pass tells the truth

        $lecture = $this->lectureFor($cut, 7200); // the browser declared two hours
        $this->fakeGemini();

        $transcript = app(GeminiService::class)->transcribe($lecture);

        // The cut file's header still says 3600 s (and 7200 s was declared) but only about 1440 s decodes: two chunks, none past the real end.
        $chunks = LectureTranscriptChunk::where('lecture_id', $lecture->id)->orderBy('start_ms')->get();
        $this->assertCount(2, $chunks);
        $this->assertEqualsWithDelta(1440.0, $chunks->sum('duration_ms') / 1000, 30.0);
        $this->assertSame(2, $this->interactionCalls);
        $expected = $this->groundTruth(1440.0);
        $this->assertGreaterThan(0.97 * count($expected), count(explode(' ', $transcript)));       // everything that exists is transcribed
    }

    public function test_a_wrong_declared_length_does_not_shorten_the_transcript(): void
    {
        $source = $this->makeMedia('wrong.mp3', [['speech', 3700.0]], ['-c:a', 'libmp3lame', '-b:a', '16k']);
        $lecture = $this->lectureFor($source, 600); // declared 10 minutes, really 61 minutes
        $this->fakeGemini();

        $transcript = app(GeminiService::class)->transcribe($lecture);

        $this->assertSame(implode(' ', $this->groundTruth(3700.0)), $transcript);
        $this->assertCount(5, LectureTranscriptChunk::where('lecture_id', $lecture->id)->get());
    }

    public function test_interrupted_processing_resumes_without_resending_finished_chunks(): void
    {
        $source = $this->makeMedia('resume.mp3', [['speech', 3700.0]], ['-c:a', 'libmp3lame', '-b:a', '16k']);
        $lecture = $this->lectureFor($source);
        $this->fakeGemini();
        $this->failCall = 3; // the provider call of chunk 3 times out after submission (outcome unknown)

        try {
            app(GeminiService::class)->transcribe($lecture);
            $this->fail('expected the timeout');
        } catch (ConnectionException) {
            // worker interrupted here
        }

        $this->assertSame(2, LectureTranscriptChunk::where('lecture_id', $lecture->id)->where('status', 'done')->count());
        $callsBefore = $this->interactionCalls;

        $transcript = app(GeminiService::class)->transcribe($lecture); // worker restarted / job retried

        $this->assertSame($callsBefore + 3, $this->interactionCalls);                            // chunk 3 once more + chunks 4 and 5: chunks 1-2 not re-sent
        $this->assertSame(implode(' ', $this->groundTruth(3700.0)), $transcript);
        $this->assertSame(5, \App\Models\AiRequest::where('feature', 'transcribe')->count());    // one billed row per finished chunk: no duplicate for 1-2
    }
}
