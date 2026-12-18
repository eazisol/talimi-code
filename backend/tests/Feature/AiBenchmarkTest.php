<?php

namespace Tests\Feature;

use App\Services\SummaryPipeline\BenchmarkMetrics;
use Tests\TestCase;

class AiBenchmarkTest extends TestCase
{
    public function test_command_refuses_to_make_paid_calls_without_budget_confirmation(): void
    {
        $this->artisan('ai:benchmark', ['transcript' => __FILE__])->assertFailed();
    }

    public function test_metrics_measure_numbers_terms_links_and_leftover_markers(): void
    {
        $src = 'Carbon has 6 protons. Carbon is light. Carbon bonds. Water boils at 100 degrees. Chemistry Chemistry Chemistry.';
        $out = "Carbon has 6 protons [00:10](#t=10). It boils at 99 degrees. {{src:s1}}\n| a | b |\n";
        $m = BenchmarkMetrics::measure($src, $out);

        $this->assertSame(0.5, $m['number_recall']);       // 6 kept, 100 lost
        $this->assertSame(1, $m['unsupported_numbers']);   // 99 invented
        $this->assertSame(1, $m['timestamp_links']);
        $this->assertSame(1, $m['raw_markers_left']);
        $this->assertSame(1, $m['table_blocks']);
        $this->assertLessThan(1, $m['term_recall']);
    }
}
