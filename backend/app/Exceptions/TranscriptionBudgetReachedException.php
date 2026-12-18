<?php

namespace App\Exceptions;

use RuntimeException;

/**
 * Raised between two chunks when a worker has used its time budget (config media.transcription.job_budget_seconds). It is not a
 * failure: the job re-queues itself and the next run resumes at the first unfinished chunk.
 */
class TranscriptionBudgetReachedException extends RuntimeException {}
