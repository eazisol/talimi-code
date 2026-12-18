<?php

return [
    // off = the existing single-call summary (unchanged). review|study|full = structured pipeline.
    // Default off until a real automated benchmark has been run (Platform Settings: ai.summary_pipeline_mode).
    'mode' => 'off',
    // Hard guardrails per lecture run (Platform Settings). A run that reaches them FAILS (resumable), it never publishes a partial summary.
    'max_calls' => 60,
    'max_tokens' => 600000,
    'max_attempts' => 2,
    // Evidence-grounded review of every section, with one targeted repair when real issues are reported.
    'review' => true,
    // study/full modes: one grounded call for glossary, multiple-choice, open questions with model answers and a revision checklist.
    'study_materials' => true,
    // Planning is windowed so a very long transcript never exceeds a model's input limit.
    'plan_window_chars' => 60000,
    'min_section_chars' => ['review' => 150, 'study' => 400, 'full' => 700],
];
