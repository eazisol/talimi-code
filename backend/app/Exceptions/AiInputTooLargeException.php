<?php

namespace App\Exceptions;

/**
 * HTTP 400 because the request exceeds the model's input-token limit (e.g. "Maximum input tokens 98304, actual 143237").
 * Deterministic: repeating the same request can never succeed, so it is never retried as-is. Chunked transcription splits the
 * affected chunk instead.
 */
class AiInputTooLargeException extends AiInputRejectedException {}
