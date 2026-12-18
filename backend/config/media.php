<?php

/*
 | Server-side media tooling (FFmpeg / FFprobe) used to split long lecture recordings into short transcription chunks.
 | Infrastructure only: paths are set in backend/.env by the server owner, never from the Admin UI, and never put on the global PATH.
 | See docs/deployment/FFMPEG_SETUP.md.
 */
return [
    'ffmpeg' => [
        // Absolute path to a portable ffmpeg(.exe) / ffprobe(.exe). Empty = chunking unavailable.
        'binary' => env('FFMPEG_BINARY'),
        'probe' => env('FFPROBE_BINARY'),
        'timeout' => (int) env('FFMPEG_TIMEOUT', 900),
    ],

    'transcription' => [
        // Ask the model for [mm:ss] paragraph markers (Platform Settings: ai.transcript_timestamps). Off = plain transcripts exactly as before.
        'timestamps' => false,
        // Recordings up to this length are sent in one request (verified exact up to 31 minutes; the model limit is 1 hour per request).
        'single_pass_max_seconds' => (int) env('TRANSCRIBE_SINGLE_PASS_MAX_SECONDS', 1800),
        // Default and maximum chunk length. The maximum is a hard ceiling for any configured value.
        'chunk_seconds' => (int) env('TRANSCRIBE_CHUNK_SECONDS', 900),
        'max_chunk_seconds' => 1800,
        // Adaptive splitting stops here: a chunk shorter than twice this is never halved.
        'min_chunk_seconds' => 60,
        // A trailing piece shorter than this is merged into the previous chunk.
        'min_tail_seconds' => 60,
        // Attempts per chunk before the lecture fails (rate limits and outages do not consume an attempt).
        'max_chunk_attempts' => (int) env('TRANSCRIBE_MAX_CHUNK_ATTEMPTS', 3),
        // Seconds of audio re-read before each chunk (except the first) so words cut at a boundary are heard whole; the repeated text is removed when merging.
        'overlap_seconds' => (int) env('TRANSCRIBE_OVERLAP_SECONDS', 6),
        // Submissions per chunk whose outcome is unknown (timeout / worker killed while the request was in flight). Each may already be billed, so the default allows ONE re-send.
        'max_ambiguous_submissions' => (int) env('TRANSCRIBE_MAX_AMBIGUOUS_SUBMISSIONS', 2),
        // A chunk with less than this many seconds above the speech threshold is confirmed silent by FFmpeg and is not sent to the provider.
        'silent_speech_seconds' => 1.0,
        'silence_noise_db' => -35,
        // Normal speech is 100-200 words/min; more than this is generated continuation, not transcription.
        'max_words_per_minute' => 450,
        // A worker stops taking new chunks after this many seconds and re-queues the lecture, so the 1800 s job timeout (failOnTimeout) is never hit.
        'job_budget_seconds' => (int) env('TRANSCRIBE_JOB_BUDGET_SECONDS', 1300),
    ],
];
