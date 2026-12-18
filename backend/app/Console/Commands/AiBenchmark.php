<?php

namespace App\Console\Commands;

use App\Models\Lecture;
use App\Models\SummaryPipelineRun;
use App\Services\AiService;
use App\Services\SummaryPipeline\BenchmarkMetrics;
use App\Services\SummaryPipeline\SummaryPipeline;
use Illuminate\Console\Command;

/**
 * Benchmark harness for the summary pipeline. It makes REAL provider calls (paid), so it refuses to run unless the owner has
 * reconciled the AI budget and says so explicitly. Output is measured (tokens, calls, time) and deterministic signals only; it
 * never states that quality is verified: that needs a human comparison with the reference output.
 */
class AiBenchmark extends Command
{
    protected $signature = 'ai:benchmark {transcript : Path to a transcript text file you are authorised to use} {--lecture= : Existing lecture id to attach the run to} {--mode=study : review|study|full} {--budget-reconciled : Confirm the owner reconciled the AI budget (required)}';

    protected $description = 'Run the summary pipeline once on a transcript and print measured metrics (paid provider calls).';

    public function handle(AiService $ai): int
    {
        if (! $this->option('budget-reconciled')) {
            $this->error('Refused: this command makes paid provider calls. Run it only after the owner reconciled the AI budget, with --budget-reconciled.');

            return self::FAILURE;
        }
        $path = (string) $this->argument('transcript');
        if (! is_file($path)) {
            $this->error('Transcript file not found.');

            return self::FAILURE;
        }
        $lecture = Lecture::find((int) $this->option('lecture'));
        if (! $lecture) {
            $this->error('--lecture=<id> of an existing (disposable) lecture is required.');

            return self::FAILURE;
        }
        $transcript = (string) file_get_contents($path);
        $started = microtime(true);
        $result = (new SummaryPipeline($ai))->run($lecture, $transcript, (string) $this->option('mode'));
        $seconds = round(microtime(true) - $started, 1);
        $run = SummaryPipelineRun::where('lecture_id', $lecture->id)->first();

        $this->line(json_encode([
            'label' => 'measured (calls, tokens, seconds) and deterministic signals; NOT a quality verdict',
            'mode' => $this->option('mode'),
            'seconds' => $seconds,
            'tokens' => $result['tokens_used'],
            'calls' => $run?->calls,
            'stage_usage' => $run?->stage_usage,
            'flags' => array_count_values(array_column($result['flags'], 'type')),
            'signals' => BenchmarkMetrics::measure($transcript, $result['content']),
            'cost' => 'not computed here: see Admin > Expenses (per-request cost status)',
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

        return self::SUCCESS;
    }
}
