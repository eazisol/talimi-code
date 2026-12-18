<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SummaryPipelineRun extends Model
{
    protected $fillable = ['lecture_id', 'mode', 'prompt_version', 'input_hash', 'status', 'segments', 'plan', 'sections', 'flags', 'stage_usage', 'calls', 'tokens', 'failure_reason'];

    protected function casts(): array
    {
        return ['segments' => 'array', 'plan' => 'array', 'sections' => 'array', 'flags' => 'array', 'stage_usage' => 'array'];
    }
}
