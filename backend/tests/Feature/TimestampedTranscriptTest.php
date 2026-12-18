<?php

namespace Tests\Feature;

use App\Services\SummaryPipeline\TranscriptSegmenter;
use App\Services\TimestampedTranscript as T;
use Tests\TestCase;

/** Pure-function tests: absolute times across chunks, overlap, order, coverage. No provider is called. */
class TimestampedTranscriptTest extends TestCase
{
    public function test_parse_window_converts_to_absolute_and_keeps_plain_preamble(): void
    {
        $r = T::parseWindow("intro words\n\n[00:05] first\n\n[01:10] second\n\n[1:02:03] later", 900000, 5400000);
        $this->assertSame([null, 905000, 970000, 900000 + 3723000], array_column($r['segments'], 'start_ms'));
        $this->assertSame([], $r['flags']);
    }

    public function test_out_of_order_and_beyond_window_markers_lose_their_time_but_keep_their_text(): void
    {
        $r = T::parseWindow("[00:30] a\n\n[00:10] b\n\n[50:00] c", 0, 60000);
        $this->assertSame([30000, null, null], array_column($r['segments'], 'start_ms'));
        $this->assertSame(['b', 'c'], array_slice(array_column($r['segments'], 'text'), 1));
        $this->assertEqualsCanonicalizing(['timestamp_out_of_order', 'timestamp_beyond_window'], array_column($r['flags'], 'type'));
    }

    public function test_chunks_with_overlap_are_converted_deduplicated_and_ordered(): void
    {
        // Chunk 1: 0..900 s. Chunk 2 starts at 900 s with 6 s lead-in (window starts at 894 s).
        $chunks = [
            ['start_ms' => 0, 'overlap_ms' => 0, 'duration_ms' => 900000, 'transcript' => "[00:00] opening\n\n[14:50] ending of part one"],
            ['start_ms' => 900000, 'overlap_ms' => 6000, 'duration_ms' => 900000, 'transcript' => "[00:00] ending of part one\n\n[00:08] new material starts here\n\n[10:00] deep in part two"],
        ];
        $m = T::mergeChunks($chunks);
        $this->assertSame([0, 890000, 902000, 1494000], array_column($m['segments'], 'start_ms'));
        $this->assertStringContainsString('[00:00] opening', $m['text']);
        $this->assertStringContainsString('[15:02] new material starts here', $m['text']);
        $this->assertStringNotContainsString('[14:54] ending of part one', $m['text']); // the lead-in copy was dropped
        // The result is readable by the summary pipeline's segmenter with the same offsets.
        $seg = (new TranscriptSegmenter)->segment($m['text']);
        $this->assertSame([0, 890, 902, 1494], array_column($seg, 'start'));
    }

    public function test_duplicate_segments_and_coverage_gaps_are_reported(): void
    {
        $m = T::mergeChunks([['start_ms' => 0, 'overlap_ms' => 0, 'duration_ms' => 3600000, 'transcript' => "[00:00] same\n\n[00:30] same\n\n[50:00] far later"]]);
        $this->assertContains('duplicate_segment', array_column($m['flags'], 'type'));
        $gaps = T::coverageFlags($m['segments'], 3600000);
        $this->assertNotEmpty($gaps);
        $this->assertStringContainsString('00:00', $gaps[0]['detail']);
        $this->assertSame([], T::coverageFlags([['start_ms' => 0, 'text' => 'x'], ['start_ms' => 100000, 'text' => 'y']], 150000));
    }

    public function test_hebrew_and_arabic_text_survive_and_plain_transcripts_are_untouched(): void
    {
        $m = T::mergeChunks([['start_ms' => 0, 'overlap_ms' => 0, 'duration_ms' => 60000, 'transcript' => "[00:00] שלום עולם\n\n[00:20] مرحبا بالعالم"]]);
        $this->assertStringContainsString('שלום עולם', $m['text']);
        $this->assertStringContainsString('مرحبا بالعالم', $m['text']);
        $plain = T::parseWindow('Just a plain paragraph.', 0, 1000);
        $this->assertSame([null], array_column($plain['segments'], 'start_ms'));
        $this->assertSame('00:59', T::fmt(59999));
        $this->assertSame('01:00:00', T::fmt(3600000));
    }
}
