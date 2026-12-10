<?php

namespace Tests\Unit;

use App\Services\TranscriptMerger;
use PHPUnit\Framework\TestCase;

class TranscriptMergerTest extends TestCase
{
    public function test_the_repeated_boundary_text_appears_once(): void
    {
        $a = 'the light dependent reactions produce ATP and NADPH which power the Calvin cycle in the stroma';
        $b = 'power the Calvin cycle in the stroma where carbon dioxide is fixed into glucose';

        $this->assertSame(
            'the light dependent reactions produce ATP and NADPH which power the Calvin cycle in the stroma where carbon dioxide is fixed into glucose',
            TranscriptMerger::merge([$a, $b]),
        );
    }

    public function test_case_and_punctuation_do_not_prevent_the_match(): void
    {
        $merged = TranscriptMerger::merge(['He said, "Water is split, oxygen is released."', 'WATER is split oxygen is released, and carbon dioxide is fixed.']);

        $this->assertSame(1, substr_count(strtolower($merged), 'oxygen is released'));
        $this->assertStringStartsWith('He said,', $merged);
        $this->assertStringEndsWith('and carbon dioxide is fixed.', $merged);
    }

    public function test_a_word_cut_by_the_boundary_is_replaced_by_the_whole_word_heard_in_the_overlap(): void
    {
        // The first window ends in the middle of "photosynthesis"; the second one starts earlier and heard it whole.
        $merged = TranscriptMerger::merge([
            'green plants convert light energy into chemical energy during photosynth',
            'convert light energy into chemical energy during photosynthesis in the chloroplast',
        ]);

        $this->assertSame('green plants convert light energy into chemical energy during photosynthesis in the chloroplast', $merged);
    }

    public function test_nothing_is_dropped_when_there_is_no_confident_match(): void
    {
        $merged = TranscriptMerger::merge(['first part ends here', 'second part begins somewhere else entirely']);

        $this->assertSame('first part ends here second part begins somewhere else entirely', $merged);
    }

    public function test_a_two_word_coincidence_is_not_treated_as_overlap(): void
    {
        $merged = TranscriptMerger::merge(['we study the cell', 'the cell is the unit of life']);

        $this->assertSame('we study the cell the cell is the unit of life', $merged); // only 2 words match: kept, never lose speech
    }

    public function test_silent_chunks_are_skipped_and_order_is_preserved(): void
    {
        $this->assertSame('one two three four five six', TranscriptMerger::merge(['one two three', '', '   ', 'four five six']));
        $this->assertSame('', TranscriptMerger::merge(['', '']));
    }

    public function test_a_long_overlap_with_the_whole_window_repeated_is_deduplicated(): void
    {
        $words = array_map(fn ($i) => "w{$i}", range(1, 300));
        $a = implode(' ', array_slice($words, 0, 150));
        $b = implode(' ', array_slice($words, 135, 165)); // 15 words re-read before the boundary

        $this->assertSame(implode(' ', $words), TranscriptMerger::merge([$a, $b]));
    }

    public function test_three_windows_merge_without_loss_or_duplication(): void
    {
        $words = array_map(fn ($i) => "t{$i}", range(1, 450));
        $parts = [
            implode(' ', array_slice($words, 0, 150)),
            implode(' ', array_slice($words, 140, 160)),
            implode(' ', array_slice($words, 290, 160)),
        ];

        $this->assertSame(implode(' ', $words), TranscriptMerger::merge($parts));
    }

    public function test_arabic_and_hebrew_text_merges_the_same_way(): void
    {
        $ar = TranscriptMerger::merge(['يقوم النبات بتحويل الطاقة الضوئية إلى طاقة كيميائية أثناء عملية', 'إلى طاقة كيميائية أثناء عملية البناء الضوئي في البلاستيدات']);
        $he = TranscriptMerger::merge(['הצמח הופך אנרגיית אור לאנרגיה כימית במהלך תהליך', 'לאנרגיה כימית במהלך תהליך הפוטוסינתזה בכלורופלסט']);

        $this->assertSame('يقوم النبات بتحويل الطاقة الضوئية إلى طاقة كيميائية أثناء عملية البناء الضوئي في البلاستيدات', $ar);
        $this->assertSame('הצמח הופך אנרגיית אור לאנרגיה כימית במהלך תהליך הפוטוסינתזה בכלורופלסט', $he);
    }
}
