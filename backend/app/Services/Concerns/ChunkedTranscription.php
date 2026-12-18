<?php

namespace App\Services\Concerns;

use App\Exceptions\AiEmptyTranscriptionException;
use App\Exceptions\AiInputTooLargeException;
use App\Exceptions\AiQuotaExhaustedException;
use App\Exceptions\AiRateLimitedException;
use App\Exceptions\AiRequestFailedException;
use App\Exceptions\TranscriptionBudgetReachedException;
use App\Models\Lecture;
use App\Models\LectureTranscriptChunk;
use App\Services\AiUsageRecorder;
use App\Services\AudioChunker;
use App\Services\TranscriptMerger;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Persistent chunked transcription for recordings the model cannot take in one request (limit: 1 hour / 98,304 input tokens per
 * request; 25 audio tokens per second). Used by GeminiService only (it relies on its private upload/transcribe helpers).
 *
 * - Chunks are rows in lecture_transcript_chunks. A chunk is CLAIMED atomically (pending -> processing) before anything is sent, so
 *   two workers can never submit the same chunk, and a finished chunk is never re-sent or re-billed on a retry or worker restart.
 * - Words at a boundary: every chunk after the first re-reads `overlap_seconds` of audio before its start; the repeated text is
 *   removed when merging (TranscriptMerger). The original audio file is only ever read.
 * - A chunk FFmpeg confirms has no speech is finished without a provider call (no cost). A silent chunk never fails a lecture.
 * - A provider call whose outcome is unknown (timeout, worker killed while in flight) may already be billed: it is re-sent at most
 *   `max_ambiguous_submissions` - 1 times, then the chunk fails with a clear reason instead of paying again.
 * - A chunk refused for its input-token size is split in two (adaptive splitting); it is never retried unchanged.
 * - Usage is recorded once per successful provider response, in the same transaction that marks the chunk done.
 * - The transcript is only returned (and so only summarised) when the finished chunks tile the whole recording without a gap.
 */
trait ChunkedTranscription
{
    private function shouldTranscribeInChunks(Lecture $lecture): bool
    {
        if (LectureTranscriptChunk::where('lecture_id', $lecture->id)->exists()) {
            return true; // resume an interrupted chunked run
        }

        $duration = $this->recordingSeconds($lecture);

        return $duration !== null && $duration > (int) config('media.transcription.single_pass_max_seconds', 1800);
    }

    /** The decoded length wins over the length the browser declared (a wrong declared length must not shorten the transcript). */
    private function recordingSeconds(Lecture $lecture): ?float
    {
        $path = Storage::disk('private')->path($lecture->audio_path);
        $probed = is_file($path) ? app(AudioChunker::class)->duration($path) : null;
        $declared = $lecture->duration_seconds ? (float) $lecture->duration_seconds : null;

        if ($probed !== null && $declared !== null && abs($probed - $declared) > max(5.0, 0.05 * $declared)) {
            Log::warning('Declared lecture length differs from the decoded length; using the decoded length', [
                'lecture_id' => $lecture->id, 'declared_seconds' => $declared, 'decoded_seconds' => $probed,
            ]);
        }

        return $probed ?? $declared;
    }

    private function transcribeInChunks(Lecture $lecture): string
    {
        $chunker = app(AudioChunker::class);

        if (! $chunker->available()) {
            // No wrong transcript and no spend: say so plainly (the message is shown to the student, so it carries no paths or secrets).
            throw new AiRequestFailedException('Long recordings are temporarily unavailable on this server. Please retry later or upload a shorter recording.');
        }

        $lock = Cache::lock('transcribe-chunks:'.$lecture->id, 2100);

        if (! $lock->get()) {
            // Another worker is on this lecture: do nothing here (a retry later finds the chunks finished).
            throw new AiRateLimitedException('This lecture is already being transcribed.');
        }

        $tmp = storage_path('app/tmp/transcribe-'.$lecture->id.'-'.Str::lower(Str::random(8)));

        try {
            $source = Storage::disk('private')->path($lecture->audio_path);
            $total = $this->ensureChunkPlan($lecture, $source, $chunker);
            $this->recoverInterruptedChunks($lecture);

            if (! is_dir($tmp) && ! @mkdir($tmp, 0775, true) && ! is_dir($tmp)) {
                throw new AiRequestFailedException('Audio could not be prepared for transcription.');
            }

            $deadline = microtime(true) + (int) config('media.transcription.job_budget_seconds', 1300);
            $completedHere = 0;

            while ($chunk = $this->nextUnfinishedChunk($lecture)) {
                if ($completedHere > 0 && microtime(true) > $deadline) {
                    // Stay inside the job timeout: the job re-queues itself and resumes at this chunk (progress is guaranteed).
                    throw new TranscriptionBudgetReachedException;
                }

                $this->transcribeOneChunk($lecture, $chunk, $chunker, $source, $tmp);
                $completedHere++;
                $this->reportChunkProgress($lecture);
            }

            return $this->completeTranscript($lecture, $total);
        } finally {
            foreach (glob($tmp.'/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($tmp);
            $lock->release();
        }
    }

    /**
     * Creates the chunk rows once; a resumed run keeps them. Returns the recording length in milliseconds.
     */
    private function ensureChunkPlan(Lecture $lecture, string $source, AudioChunker $chunker): int
    {
        $declared = $lecture->duration_seconds ? (float) $lecture->duration_seconds : null;
        $probed = $chunker->duration($source);

        if (! LectureTranscriptChunk::where('lecture_id', $lecture->id)->exists()) {
            // The plan is made once, from the length that really decodes: a truncated file keeps the header length of the original, and a
            // browser recording often has none. The smaller of the known lengths wins, so no chunk is planned past the real end.
            $decoded = $chunker->decodedSeconds($source);
            $known = array_filter([$probed, $decoded], fn ($v) => $v !== null);
            $duration = $known !== [] ? min($known) : $declared;

            if ($duration === null) {
                throw new AiRequestFailedException('The recording length could not be read.');
            }

            if ($probed !== null && $decoded !== null && $decoded < $probed - max(5.0, 0.02 * $probed)) {
                Log::warning('Recording is shorter than its header claims (truncated or damaged); transcribing what decodes', [
                    'lecture_id' => $lecture->id, 'header_seconds' => $probed, 'decoded_seconds' => $decoded,
                ]);
            }

            return $this->createChunkPlan($lecture, $duration);
        }

        $first = LectureTranscriptChunk::where('lecture_id', $lecture->id)->where('status', '!=', LectureTranscriptChunk::SPLIT)->orderByDesc('start_ms')->first();

        // A resumed run keeps the plan: its length is the end of the last chunk.
        return (int) ($first ? $first->start_ms + $first->duration_ms : round(($probed ?? $declared ?? 0) * 1000));
    }

    private function createChunkPlan(Lecture $lecture, float $duration): int
    {
        if (! LectureTranscriptChunk::where('lecture_id', $lecture->id)->exists()) {
            foreach (self::planChunks($duration) as [$startMs, $durationMs]) {
                LectureTranscriptChunk::firstOrCreate(
                    ['lecture_id' => $lecture->id, 'start_ms' => $startMs, 'duration_ms' => $durationMs],
                    ['depth' => 0, 'status' => LectureTranscriptChunk::PENDING],
                );
            }
        }

        return (int) round($duration * 1000);
    }

    /**
     * A chunk still `processing` when a run starts belongs to a worker that was killed (timeout, restart, crash) while the request may
     * have been in flight. It is NOT assumed unbilled: it counts as one unknown submission and is re-sent only within the limit.
     */
    private function recoverInterruptedChunks(Lecture $lecture): void
    {
        $max = max(1, (int) config('media.transcription.max_ambiguous_submissions', 2));

        LectureTranscriptChunk::where('lecture_id', $lecture->id)->where('status', LectureTranscriptChunk::PROCESSING)->get()
            ->each(function (LectureTranscriptChunk $chunk) use ($max) {
                if ($chunk->submitted_at === null) {
                    // Interrupted before the provider call (extraction/upload): nothing was sent, nothing can be billed.
                    $chunk->update(['status' => LectureTranscriptChunk::PENDING]);

                    return;
                }

                $unknown = $chunk->ambiguous_attempts + 1;
                $chunk->update($unknown >= $max
                    ? ['status' => LectureTranscriptChunk::FAILED, 'ambiguous_attempts' => $unknown, 'failure_code' => 'ambiguous_provider_state']
                    : ['status' => LectureTranscriptChunk::PENDING, 'ambiguous_attempts' => $unknown]);

                Log::warning('Transcription chunk was interrupted after submission; outcome unknown', [
                    'lecture_id' => $chunk->lecture_id, 'chunk_id' => $chunk->id, 'unknown_submissions' => $unknown, 'resend' => $unknown < $max,
                ]);
            });
    }

    /**
     * @return array<int, array{0:int,1:int}> [start_ms, duration_ms] tiles of the recording, default 15 min, never above the 30 min maximum
     */
    public static function planChunks(float $durationSeconds): array
    {
        $max = (int) config('media.transcription.max_chunk_seconds', 1800);
        $size = max(60, min($max, (int) config('media.transcription.chunk_seconds', 900)));
        $tail = (int) config('media.transcription.min_tail_seconds', 60);
        $totalMs = (int) round($durationSeconds * 1000);
        $sizeMs = $size * 1000;
        $plan = [];

        for ($start = 0; $start < $totalMs; $start += $sizeMs) {
            $plan[] = [$start, min($sizeMs, $totalMs - $start)];
        }

        // A tiny trailing piece is absorbed by the previous chunk while that stays under the maximum.
        $count = count($plan);
        if ($count > 1 && $plan[$count - 1][1] < $tail * 1000 && $plan[$count - 2][1] + $plan[$count - 1][1] <= $max * 1000) {
            $plan[$count - 2][1] += $plan[$count - 1][1];
            array_pop($plan);
        }

        return $plan;
    }

    private function nextUnfinishedChunk(Lecture $lecture): ?LectureTranscriptChunk
    {
        return LectureTranscriptChunk::where('lecture_id', $lecture->id)
            ->where('status', LectureTranscriptChunk::PENDING)
            ->orderBy('start_ms')->first();
    }

    private function transcribeOneChunk(Lecture $lecture, LectureTranscriptChunk $chunk, AudioChunker $chunker, string $source, string $tmp): void
    {
        $maxAttempts = (int) config('media.transcription.max_chunk_attempts', 3);

        if ($chunk->attempts >= $maxAttempts) {
            $chunk->update(['status' => LectureTranscriptChunk::FAILED, 'failure_code' => 'attempts_exhausted']);

            throw new AiRequestFailedException('A part of the recording could not be transcribed after several attempts.');
        }

        // Atomic claim: only one worker can take a pending chunk; a second one gets 0 rows and skips it.
        $claimed = LectureTranscriptChunk::whereKey($chunk->id)->where('status', LectureTranscriptChunk::PENDING)
            ->update(['status' => LectureTranscriptChunk::PROCESSING, 'attempts' => DB::raw('attempts + 1'), 'submitted_at' => null, 'updated_at' => now()]);

        if ($claimed !== 1) {
            return;
        }

        $chunk->refresh();
        $leadMs = $chunk->start_ms > 0 ? min($chunk->start_ms, (int) config('media.transcription.overlap_seconds', 6) * 1000) : 0;
        $windowMs = $chunk->duration_ms + $leadMs;
        $local = $tmp.'/chunk-'.$chunk->id.'.mp3';

        try {
            $chunker->extract($source, ($chunk->start_ms - $leadMs) / 1000, $windowMs / 1000, $local);
        } catch (RuntimeException $e) {
            Log::error('Chunk extraction failed', ['lecture_id' => $lecture->id, 'chunk_id' => $chunk->id, 'error' => $e->getMessage()]);
            $chunk->update(['status' => LectureTranscriptChunk::FAILED, 'failure_code' => 'extract_failed']);

            throw new AiRequestFailedException('The audio could not be split for transcription.');
        }

        $speech = $chunker->speechSeconds($local, $windowMs / 1000);
        $chunk->update(['overlap_ms' => $leadMs, 'speech_seconds' => $speech]);

        if ($speech !== null && $speech < (float) config('media.transcription.silent_speech_seconds', 1.0)) {
            // Confirmed no speech: finish the chunk without a provider call (no request, no cost, no failure).
            $chunk->update(['status' => LectureTranscriptChunk::DONE, 'silent' => true, 'transcript' => '', 'failure_code' => null]);
            @unlink($local);

            return;
        }

        $file = null;
        $submitted = false;
        $started = microtime(true);

        try {
            $file = $this->uploadAudioFile($lecture, $local, AudioChunker::MIME);
            // From here a response may be generated (and billed) even if we never see it.
            $chunk->update(['submitted_at' => now()]);
            $submitted = true;
            [$text, $result, $model] = $this->transcribeFileWithFallback($lecture, $file);
        } catch (AiInputTooLargeException $e) {
            $this->discard($file, $local);
            $this->splitChunk($lecture, $chunk); // never an unchanged retry of a token-limit refusal

            return;
        } catch (ConnectionException $e) {
            $this->discard($file, $local);

            if (! $submitted) {
                $chunk->update(['status' => LectureTranscriptChunk::PENDING]); // failed before anything was generated: safe to try again

                throw $e;
            }

            $this->handleUnknownOutcome($chunk, $e);

            throw $e;
        } catch (AiRateLimitedException|AiQuotaExhaustedException $e) {
            // The provider refused the request (429/503): nothing was generated, so this attempt does not count.
            $chunk->update(['status' => LectureTranscriptChunk::PENDING, 'attempts' => DB::raw('attempts - 1')]);
            $this->discard($file, $local);

            throw $e;
        } catch (AiRequestFailedException $e) {
            $this->discard($file, $local);

            if ($e->getPrevious() instanceof AiEmptyTranscriptionException && $this->noSpeechPlausible($speech, $windowMs)) {
                $chunk->update(['status' => LectureTranscriptChunk::DONE, 'transcript' => '', 'failure_code' => null]);

                return;
            }

            $chunk->update(['status' => LectureTranscriptChunk::FAILED, 'failure_code' => Str::limit(class_basename($e->getPrevious() ?? $e), 40, '')]);

            throw $e;
        } catch (Throwable $e) {
            $chunk->update(['status' => LectureTranscriptChunk::FAILED, 'failure_code' => Str::limit(class_basename($e), 40, '')]);
            $this->discard($file, $local);

            throw $e;
        }

        $this->discard($file, $local);
        $this->completeChunk($lecture, $chunk, $text, $result, $model, (int) round((microtime(true) - $started) * 1000), $windowMs);
    }

    /** Few seconds above the speech threshold in an audible-looking window: an empty answer is believable. Unknown is never "plausible". */
    private function noSpeechPlausible(?float $speechSeconds, int $windowMs): bool
    {
        return $speechSeconds !== null && $speechSeconds < max(5.0, 0.1 * $windowMs / 1000);
    }

    /** A timeout after submission: the provider may have answered and billed. Re-send once, then stop paying. */
    private function handleUnknownOutcome(LectureTranscriptChunk $chunk, Throwable $e): void
    {
        $unknown = $chunk->ambiguous_attempts + 1;
        $max = max(1, (int) config('media.transcription.max_ambiguous_submissions', 2));

        if ($unknown >= $max) {
            $chunk->update(['status' => LectureTranscriptChunk::FAILED, 'ambiguous_attempts' => $unknown, 'failure_code' => 'ambiguous_provider_state']);

            throw new AiRequestFailedException('The AI provider did not confirm a part of the recording and it was not sent again to avoid a duplicate charge. You can retry this lecture.', 0, $e);
        }

        $chunk->update(['status' => LectureTranscriptChunk::PENDING, 'ambiguous_attempts' => $unknown]);
    }

    private function discard(?array $file, string $local): void
    {
        if ($file !== null) {
            $this->deleteFile($file['name']);
        }

        @unlink($local);
    }

    /** Replaces a refused chunk by two halves. A chunk that is already minimal cannot be split and fails. */
    private function splitChunk(Lecture $lecture, LectureTranscriptChunk $chunk): void
    {
        $minMs = (int) config('media.transcription.min_chunk_seconds', 60) * 1000;

        if ($chunk->duration_ms < 2 * $minMs) {
            $chunk->update(['status' => LectureTranscriptChunk::FAILED, 'failure_code' => 'too_large']);

            throw new AiRequestFailedException('A short part of the recording is still too large for transcription.');
        }

        $firstMs = intdiv($chunk->duration_ms, 2);

        DB::transaction(function () use ($lecture, $chunk, $firstMs) {
            $chunk->update(['status' => LectureTranscriptChunk::SPLIT, 'failure_code' => 'input_too_large']);

            foreach ([[$chunk->start_ms, $firstMs], [$chunk->start_ms + $firstMs, $chunk->duration_ms - $firstMs]] as [$start, $duration]) {
                LectureTranscriptChunk::create([
                    'lecture_id' => $lecture->id, 'parent_id' => $chunk->id, 'depth' => $chunk->depth + 1,
                    'start_ms' => $start, 'duration_ms' => $duration, 'status' => LectureTranscriptChunk::PENDING,
                ]);
            }
        });

        Log::warning('Transcription chunk exceeded the model input limit and was split', [
            'lecture_id' => $lecture->id, 'chunk_id' => $chunk->id, 'duration_ms' => $chunk->duration_ms,
        ]);
    }

    /** @param array<string, mixed> $result */
    private function completeChunk(Lecture $lecture, LectureTranscriptChunk $chunk, string $text, array $result, string $model, int $durationMs, int $windowMs): void
    {
        $usage = $this->transcriptionUsage($result);

        // The provider answered, so it is billed whatever we think of the text: usage is recorded in every case.
        DB::transaction(function () use ($lecture, $chunk, $text, $model, $usage, $durationMs, $windowMs) {
            $requestId = app(AiUsageRecorder::class)->record('gemini', $model, 'transcribe', $lecture, $durationMs, $usage + [
                'audio_seconds' => (int) round($windowMs / 1000),
            ]);

            $chunk->update([
                'status' => LectureTranscriptChunk::DONE, 'transcript' => $text, 'model' => $model,
                'input_tokens' => $usage['input'], 'output_tokens' => $usage['output'], 'thought_tokens' => $usage['thought'],
                'total_tokens' => $usage['total'], 'ai_request_id' => $requestId, 'failure_code' => null,
            ]);
        });

        $minutes = max($windowMs / 60000, 1 / 60);
        $wordsPerMinute = str_word_count($text) / $minutes;

        if ($windowMs >= 60_000 && $wordsPerMinute > (int) config('media.transcription.max_words_per_minute', 450)) {
            // Normal speech is 100-200 words per minute: this is generated continuation, not a transcript. It must not reach the summary.
            Log::warning('Implausibly dense transcript for a chunk', ['lecture_id' => $lecture->id, 'chunk_id' => $chunk->id, 'words_per_minute' => (int) $wordsPerMinute]);
            $chunk->update(['status' => LectureTranscriptChunk::FAILED, 'failure_code' => 'implausible_density']);

            throw new AiRequestFailedException('A part of the transcript looked invalid and was rejected. You can retry this lecture.');
        }
    }

    private function reportChunkProgress(Lecture $lecture): void
    {
        $leaves = LectureTranscriptChunk::where('lecture_id', $lecture->id)->where('status', '!=', LectureTranscriptChunk::SPLIT);
        $total = (clone $leaves)->sum('duration_ms');
        $done = (clone $leaves)->where('status', LectureTranscriptChunk::DONE)->sum('duration_ms');
        $from = Lecture::STAGE_PROGRESS['transcribing'];
        $to = Lecture::STAGE_PROGRESS['transcribed'] - 1;

        $lecture->update([
            'progress' => $total > 0 ? (int) ($from + floor(($to - $from) * $done / $total)) : $from,
            'heartbeat_at' => now(),
        ]);
    }

    /**
     * Completeness gate, then the ordered, de-duplicated merge. The summary is only generated from a transcript whose finished chunks
     * tile the whole recording: no pending/failed chunk, no gap, no overlap between chunk cores, nothing missing at the end.
     */
    private function completeTranscript(Lecture $lecture, int $totalMs): string
    {
        $leaves = LectureTranscriptChunk::where('lecture_id', $lecture->id)->where('status', '!=', LectureTranscriptChunk::SPLIT)
            ->orderBy('start_ms')->get();

        $expected = 0;
        $complete = $leaves->isNotEmpty();

        foreach ($leaves as $leaf) {
            if ($leaf->status !== LectureTranscriptChunk::DONE || $leaf->start_ms !== $expected) {
                $complete = false;
                break;
            }
            $expected += $leaf->duration_ms;
        }

        // Rounding of the probed length may leave up to a second.
        if (! $complete || $expected < $totalMs - 1500) {
            Log::error('Chunked transcript is incomplete; not summarising', ['lecture_id' => $lecture->id, 'covered_ms' => $expected, 'total_ms' => $totalMs]);

            throw new AiRequestFailedException('The transcript is incomplete, so no summary was created. You can retry this lecture.');
        }

        if (config('media.transcription.timestamps') && $leaves->contains(fn ($l) => preg_match('/^\s*\[\d{1,3}:\d{2}/m', (string) $l->transcript))) {
            $merged = \App\Services\TimestampedTranscript::mergeChunks($leaves->map(fn ($l) => [
                'start_ms' => (int) $l->start_ms, 'overlap_ms' => (int) $l->overlap_ms, 'duration_ms' => (int) $l->duration_ms, 'transcript' => $l->transcript,
            ]));
            $flags = array_merge($merged['flags'], \App\Services\TimestampedTranscript::coverageFlags($merged['segments'], $totalMs));
            if ($flags !== []) {
                Log::warning('Timestamped transcript has quality flags', ['lecture_id' => $lecture->id, 'flags' => array_slice($flags, 0, 20)]);
            }

            return $merged['text'];
        }

        return TranscriptMerger::merge($leaves->pluck('transcript')->all());
    }

    /**
     * Single place that turns a provider response into usage. Field names verified against the official reference (read 2026-12-08):
     * Interactions API `usage.total_input_tokens / total_output_tokens / total_thought_tokens / total_tokens` and generateContent
     * `usageMetadata.promptTokenCount / candidatesTokenCount / thoughtsTokenCount / totalTokenCount`. Anything the provider did not
     * report stays null (never 0), so cost can stay Unknown or fall back to the per-minute rate honestly.
     *
     * @param  array<string, mixed>  $result
     * @return array{input:?int,output:?int,thought:?int,total:?int}
     */
    private function transcriptionUsage(array $result): array
    {
        $pick = function (array $paths) use ($result): ?int {
            foreach ($paths as $path) {
                $value = data_get($result, $path);

                if (is_numeric($value)) {
                    return (int) $value;
                }
            }

            return null;
        };

        $input = $pick(['usage.total_input_tokens', 'usageMetadata.promptTokenCount']);
        $output = $pick(['usage.total_output_tokens', 'usageMetadata.candidatesTokenCount']);
        $thought = $pick(['usage.total_thought_tokens', 'usageMetadata.thoughtsTokenCount']);
        $total = $pick(['usage.total_tokens', 'usageMetadata.totalTokenCount']);

        if ($total === null && $input !== null && $output !== null) {
            $total = $input + $output + ($thought ?? 0);
        }

        if ($thought === null && $total !== null && $input !== null && $output !== null && $total > $input + $output) {
            $thought = $total - $input - $output;
        }

        return ['input' => $input, 'output' => $output, 'thought' => $thought, 'total' => $total];
    }

    /** @param array<string, mixed> $result */
    private function recordTranscriptionUsage(Lecture $lecture, string $model, array $result, int $durationMs, ?int $audioSeconds): void
    {
        app(AiUsageRecorder::class)->record('gemini', $model, 'transcribe', $lecture, $durationMs, $this->transcriptionUsage($result) + [
            'audio_seconds' => $audioSeconds,
        ]);
    }

    /** "Maximum input tokens 98304, actual 143237" style refusal (HTTP 400, invalid_request). */
    private function isInputTokenLimitResponse(string $body): bool
    {
        $message = strtolower((string) data_get(json_decode($body, true), 'error.message', $body));

        return str_contains($message, 'token') && (str_contains($message, 'maximum') || str_contains($message, 'exceed') || str_contains($message, 'limit'));
    }
}
